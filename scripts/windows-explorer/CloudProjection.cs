using System;
using System.Collections.Generic;
using System.IO;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Text;

namespace Schooltool.Explorer
{
    internal sealed class CloudProjection : IDisposable
    {
        private const int AccessDenied = unchecked((int)0xc0000022);
        private const int CloudNetworkUnavailable = unchecked((int)0xc000cf11);
        private const int CloudFileNotInSync = unchecked((int)0xc000cf08);
        private const int TransferData = 0;
        private const int TransferPlaceholders = 4;
        private const int MaxRead = 4 * 1024 * 1024;
        private static readonly UTF8Encoding Utf8 = new UTF8Encoding(false, true);

        private readonly IExplorerSource source;
        private readonly string root;
        private readonly CallbackRegistration[] callbacks;
        private long connection;
        private bool registered;

        internal CloudProjection(string root, IExplorerSource source)
        {
            this.root = root;
            this.source = source;
            callbacks = new[] {
                new CallbackRegistration(0, FetchData),
                new CallbackRegistration(3, FetchFolder),
                new CallbackRegistration(9, DenyDelete),
                new CallbackRegistration(11, DenyRename),
                new CallbackRegistration(-1, null)
            };
        }

        internal void Connect()
        {
            Directory.CreateDirectory(root);
            var registration = new SyncRegistration {
                Size = SizeOf<SyncRegistration>(),
                Name = "Schooltool",
                Version = "1.0.0",
                ProviderId = new Guid("421388ec-0410-434d-85d5-bd2ace7c0e67")
            };
            var policies = new SyncPolicies {
                Size = SizeOf<SyncPolicies>(),
                Hydration = 2,
                HydrationModifier = 6, // Streaming and automatic dehydration.
                Population = 2,
                InSync = 0x100
            };

            Check(CfRegisterSyncRoot(root, ref registration, ref policies, 0));
            registered = true;
            Check(CfConnectSyncRoot(root, callbacks, IntPtr.Zero, 4, out connection));
        }

        public void Dispose()
        {
            if (connection != 0)
                CfDisconnectSyncRoot(connection);
            connection = 0;
            if (registered)
                CfUnregisterSyncRoot(root);
            registered = false;
            GC.KeepAlive(callbacks);
        }

        internal static void DetachSavedFolder(string path)
        {
            CfUnregisterSyncRoot(path);
        }

        private void FetchFolder(ref CallbackInfo info, IntPtr parameters)
        {
            var operation = Operation(info, TransferPlaceholders);
            var buffers = new List<IntPtr>();
            try
            {
                string path = ReadIdentity(info);
                var entries = source.List(path);
                var used = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
                var existing = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
                foreach (ExplorerEntry entry in entries)
                    if (IsWindowsName(entry.name))
                        existing.Add(entry.name);

                var placeholders = new List<Placeholder>();
                foreach (ExplorerEntry entry in entries)
                {
                    string relative = path.Length == 0 ? entry.name : path + "/" + entry.name;
                    string nameOnDisk = IsWindowsName(entry.name) && used.Add(entry.name)
                        ? entry.name : AvailableWindowsName(entry, relative, used, existing);
                    byte[] identity = Utf8.GetBytes(relative + (entry.directory ? "" : "\n" + entry.version));
                    IntPtr identityBuffer = Marshal.AllocHGlobal(identity.Length);
                    buffers.Add(identityBuffer);
                    Marshal.Copy(identity, 0, identityBuffer, identity.Length);
                    IntPtr name = Marshal.StringToHGlobalUni(nameOnDisk);
                    buffers.Add(name);
                    placeholders.Add(new Placeholder {
                        Name = name,
                        Attributes = entry.directory ? 0x10 : 0x100001,
                        Bytes = entry.bytes,
                        Identity = identityBuffer,
                        IdentityLength = identity.Length,
                        Flags = 2
                    });
                }

                int stride = SizeOf<Placeholder>();
                IntPtr array = IntPtr.Zero;
                if (placeholders.Count > 0)
                {
                    array = Marshal.AllocHGlobal(checked(stride * placeholders.Count));
                    buffers.Add(array);
                    for (int index = 0; index < placeholders.Count; index++)
                        Marshal.StructureToPtr(placeholders[index], IntPtr.Add(array, index * stride), false);
                }

                var transfer = new OperationParameters {
                    Size = 40,
                    Flags = 3, // Finish this folder's enumeration and surface placeholder errors.
                    Count = placeholders.Count,
                    TotalCount = placeholders.Count,
                    Array = array
                };
                Check(CfExecute(ref operation, ref transfer));
            }
            catch (Exception exception)
            {
                source.Report(exception);
                FailFolder(ref operation, Status(exception));
            }
            finally
            {
                foreach (IntPtr buffer in buffers)
                    Marshal.FreeHGlobal(buffer);
            }
        }

        private void FetchData(ref CallbackInfo info, IntPtr parameters)
        {
            var operation = Operation(info, TransferData);
            long offset = Marshal.ReadInt64(parameters, 16);
            long end = offset;
            try
            {
                end = checked(offset + Marshal.ReadInt64(parameters, 24));
                string[] identity = ReadIdentity(info).Split('\n');
                if (identity.Length != 2 || offset < 0 || end > info.FileSize)
                    throw new IOException("Die Dateiversion ist ungültig. Öffne Schooltool erneut.");

                while (offset < end)
                {
                    int length = (int)Math.Min(end - offset, MaxRead);
                    byte[] data = source.Read(identity[0], identity[1], offset, length);
                    var handle = GCHandle.Alloc(data, GCHandleType.Pinned);
                    try
                    {
                        var transfer = new OperationParameters {
                            Size = 40,
                            Buffer = handle.AddrOfPinnedObject(),
                            Offset = offset,
                            Length = length
                        };
                        Check(CfExecute(ref operation, ref transfer));
                    }
                    finally
                    {
                        handle.Free();
                    }

                    offset += length;
                }
            }
            catch (Exception exception)
            {
                source.Report(exception);
                var transfer = new OperationParameters {
                    Size = 40,
                    Status = Status(exception),
                    Offset = offset,
                    Length = end - offset
                };
                CfExecute(ref operation, ref transfer);
            }
        }

        private void DenyDelete(ref CallbackInfo info, IntPtr parameters)
        {
            Deny(ref info, 6);
        }

        private void DenyRename(ref CallbackInfo info, IntPtr parameters)
        {
            Deny(ref info, 7);
        }

        private static void Deny(ref CallbackInfo info, int type)
        {
            var operation = Operation(info, type);
            var result = new OperationParameters { Size = 16, Status = AccessDenied };
            CfExecute(ref operation, ref result);
        }

        private static void FailFolder(ref OperationInfo operation, int status)
        {
            var transfer = new OperationParameters { Size = 40, Status = status };
            CfExecute(ref operation, ref transfer);
        }

        private static int Status(Exception exception)
        {
            var request = exception as ExplorerRequestException;
            if (request != null && request.IsUnauthorized)
                return AccessDenied;
            if (request != null && request.RequiresRefresh)
                return CloudFileNotInSync;
            return CloudNetworkUnavailable;
        }

        private static string ReadIdentity(CallbackInfo info)
        {
            if (info.IdentityLength == 0)
                return "";
            if (info.IdentityLength < 0 || info.IdentityLength > 4096)
                throw new IOException("Ungültige Dateizuordnung.");
            var bytes = new byte[info.IdentityLength];
            Marshal.Copy(info.Identity, bytes, 0, bytes.Length);
            return Utf8.GetString(bytes);
        }

        internal static bool IsWindowsName(string name)
        {
            if (String.IsNullOrEmpty(name) || name.Length > 255 || name == "." || name == ".." ||
                name.EndsWith(".", StringComparison.Ordinal) || name.EndsWith(" ", StringComparison.Ordinal) ||
                name.IndexOfAny(Path.GetInvalidFileNameChars()) >= 0)
                return false;

            string stem = name.Split('.')[0].TrimEnd().ToUpperInvariant();
            return !System.Text.RegularExpressions.Regex.IsMatch(stem, @"^(CON|PRN|AUX|NUL|CONIN\$|CONOUT\$|(?:COM|LPT)[1-9¹²³])$");
        }

        internal static string AvailableWindowsName(ExplorerEntry entry, string relative, HashSet<string> used, HashSet<string> existing)
        {
            int extensionStart = entry.name.LastIndexOf('.');
            string extension = entry.directory || extensionStart <= 0 ? "" : entry.name.Substring(extensionStart);
            if (extension.Length > 20 || !IsWindowsName("Datei" + extension))
                extension = "";

            string identifier;
            using (var hash = SHA256.Create())
                identifier = BitConverter.ToString(hash.ComputeHash(Utf8.GetBytes(relative + (entry.directory ? "/" : ""))))
                    .Replace("-", "").Substring(0, 12).ToLowerInvariant();

            string baseName = "Schooltool-" + identifier;
            string name = baseName + extension;
            int suffix = 2;
            while (existing.Contains(name) || !used.Add(name))
                name = baseName + "-" + suffix++ + extension;
            return name;
        }

        private static OperationInfo Operation(CallbackInfo info, int type)
        {
            return new OperationInfo {
                Size = SizeOf<OperationInfo>(),
                Type = type,
                Connection = info.Connection,
                TransferKey = info.TransferKey,
                Correlation = info.Correlation,
                RequestKey = info.RequestKey
            };
        }

        private static int SizeOf<T>() { return Marshal.SizeOf(typeof(T)); }
        private static void Check(int result) { Marshal.ThrowExceptionForHR(result); }

        [UnmanagedFunctionPointer(CallingConvention.Winapi)]
        private delegate void CloudCallback(ref CallbackInfo info, IntPtr parameters);

        [StructLayout(LayoutKind.Sequential)]
        private struct CallbackRegistration
        {
            internal readonly int Type;
            internal readonly CloudCallback Callback;
            internal CallbackRegistration(int type, CloudCallback callback) { Type = type; Callback = callback; }
        }

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct SyncRegistration
        {
            internal int Size;
            internal string Name;
            internal string Version;
            internal IntPtr SyncRootIdentity;
            internal int SyncRootIdentityLength;
            internal IntPtr FileIdentity;
            internal int FileIdentityLength;
            internal Guid ProviderId;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct SyncPolicies
        {
            internal int Size;
            internal ushort Hydration, HydrationModifier, Population, PopulationModifier;
            internal int InSync, HardLink, PlaceholderManagement;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct CallbackInfo
        {
            internal int Size;
            internal long Connection;
            internal IntPtr Context, VolumeGuid, VolumeDos;
            internal int VolumeSerial;
            internal long SyncRootFileId;
            internal IntPtr SyncRootIdentity;
            internal int SyncRootIdentityLength;
            internal long FileId, FileSize;
            internal IntPtr Identity;
            internal int IdentityLength;
            internal IntPtr NormalizedPath;
            internal long TransferKey;
            internal byte PriorityHint;
            internal IntPtr Correlation, Process;
            internal long RequestKey;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct OperationInfo
        {
            internal int Size, Type;
            internal long Connection, TransferKey;
            internal IntPtr Correlation, SyncStatus;
            internal long RequestKey;
        }

        [StructLayout(LayoutKind.Explicit, Size = 40)]
        private struct OperationParameters
        {
            [FieldOffset(0)] internal int Size;
            [FieldOffset(8)] internal int Flags;
            [FieldOffset(12)] internal int Status;
            [FieldOffset(16)] internal IntPtr Buffer;
            [FieldOffset(24)] internal long Offset;
            [FieldOffset(32)] internal long Length;
            [FieldOffset(16)] internal long TotalCount;
            [FieldOffset(24)] internal IntPtr Array;
            [FieldOffset(32)] internal int Count;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct Placeholder
        {
            internal IntPtr Name;
            internal long Created, Accessed, Modified, Changed;
            internal int Attributes;
            internal long Bytes;
            internal IntPtr Identity;
            internal int IdentityLength, Flags, Result;
            internal long Usn;
        }

        [DllImport("cldapi.dll", CharSet = CharSet.Unicode)]
        private static extern int CfRegisterSyncRoot(string path, ref SyncRegistration registration, ref SyncPolicies policies, uint flags);
        [DllImport("cldapi.dll", CharSet = CharSet.Unicode)]
        private static extern int CfUnregisterSyncRoot(string path);
        [DllImport("cldapi.dll", CharSet = CharSet.Unicode)]
        private static extern int CfConnectSyncRoot(string path, [In] CallbackRegistration[] callbacks, IntPtr context, uint flags, out long connection);
        [DllImport("cldapi.dll")]
        private static extern int CfDisconnectSyncRoot(long connection);
        [DllImport("cldapi.dll")]
        private static extern int CfExecute(ref OperationInfo operation, ref OperationParameters parameters);
    }
}
