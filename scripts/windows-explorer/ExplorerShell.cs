using System;
using System.Diagnostics;
using System.IO;
using System.Runtime.InteropServices;
using Microsoft.Win32;

namespace Schooltool.Explorer
{
    internal sealed class ExplorerShell : IDisposable
    {
        private const string Classes = @"Software\Classes\";
        private const string DesktopNamespace = @"Software\Microsoft\Windows\CurrentVersion\Explorer\Desktop\NameSpace\";
        private const string HideDesktop = @"Software\Microsoft\Windows\CurrentVersion\Explorer\HideDesktopIcons\NewStartPanel";
        private const string Handler = Classes + "schooltool-explorer";
        private const string OwnerValue = "SchooltoolExplorerOwner";
        private const string IconOwnerValue = "SchooltoolExplorerIcon";
        private readonly string id;
        private string registeredPath;

        internal ExplorerShell(Guid id)
        {
            this.id = id.ToString("B");
        }

        internal void Register(string directory, string icon, string executable)
        {
            string key = Classes + @"CLSID\" + id;
            using (var existing = Registry.CurrentUser.OpenSubKey(key))
            {
                if (existing != null && !BelongsToClient(existing, directory, icon))
                    throw new IOException("Eine bestehende Explorer-Verknüpfung verwendet bereits diese Registrierung.");
            }

            Write(key, OwnerValue, directory);
            Write(key, IconOwnerValue, icon);
            registeredPath = directory;
            Write(key, "", "Schooltool");
            Write(key, "System.IsPinnedToNameSpaceTree", 1);
            Write(key, "SortOrderIndex", 0x42);
            Write(key + @"\DefaultIcon", "", icon + ",0");
            Write(key + @"\InProcServer32", "", Path.Combine(Environment.SystemDirectory, "shell32.dll"));
            Write(key + @"\Instance", "CLSID", "{0E5AAE11-A475-4C5B-AB00-C66DE400274E}");
            Write(key + @"\Instance\InitPropertyBag", "Attributes", 0x11);
            Write(key + @"\Instance\InitPropertyBag", "TargetFolderPath", directory);
            Write(key + @"\ShellFolder", "FolderValueFlags", 0x28);
            Write(key + @"\ShellFolder", "Attributes", unchecked((int)0xf080004d));
            string removal = key + @"\shell\SchooltoolRemoveLink";
            Write(removal, "MUIVerb", "Schooltool-Verknüpfung entfernen");
            Write(removal, "NeverDefault", "");
            Write(removal + @"\command", "", "\"" + executable + "\" " + Program.RemoveExplorerEntryCommand + " " + id);
            Write(HideDesktop, id, 1);
            Write(DesktopNamespace + id, "", "Schooltool");
            NotifyShell();
        }

        private static bool BelongsToClient(RegistryKey key, string directory, string icon)
        {
            using (var properties = key.OpenSubKey(@"Instance\InitPropertyBag"))
            using (var oldIcon = key.OpenSubKey("DefaultIcon"))
            {
                string path = key.GetValue(OwnerValue) as string ?? (properties == null ? null : properties.GetValue("TargetFolderPath") as string);
                return !String.IsNullOrEmpty(path) && oldIcon != null &&
                    String.Equals(Path.GetDirectoryName(path), Path.GetDirectoryName(directory), StringComparison.OrdinalIgnoreCase) &&
                    String.Equals(oldIcon.GetValue("") as string, icon + ",0", StringComparison.OrdinalIgnoreCase);
            }
        }

        internal static bool HandlerConflicts(string executable)
        {
            using (var existing = Registry.CurrentUser.OpenSubKey(Handler + @"\shell\open\command"))
                return existing != null && !String.Equals(existing.GetValue("") as string, HandlerCommand(executable),
                    StringComparison.OrdinalIgnoreCase);
        }

        internal static void InstallHandler(string executable)
        {
            if (HandlerConflicts(executable))
                throw new IOException("Windows hat bereits einen anderen Schooltool-Client registriert.");

            string command = HandlerCommand(executable);
            using (var existing = Registry.CurrentUser.OpenSubKey(Handler))
            using (var open = existing == null ? null : existing.OpenSubKey(@"shell\open\command"))
                if (open != null && existing.GetValue("URL Protocol") is string)
                    return;

            try
            {
                Write(Handler, "", "URL:Schooltool Explorer");
                Write(Handler, "URL Protocol", "");
                Write(Handler + @"\shell\open\command", "", command);
            }
            catch
            {
                RemoveHandler(executable);
                throw;
            }
            NotifyShell();
        }

        internal static void RemoveHandler(string executable)
        {
            bool owned;
            using (var command = Registry.CurrentUser.OpenSubKey(Handler + @"\shell\open\command"))
                owned = command != null && String.Equals(command.GetValue("") as string, HandlerCommand(executable), StringComparison.OrdinalIgnoreCase);
            if (owned)
                Registry.CurrentUser.DeleteSubKeyTree(Handler, false);
            NotifyShell();
        }

        private static string HandlerCommand(string executable)
        {
            return "\"" + executable + "\" \"%1\"";
        }

        internal void Open()
        {
            Process.Start(new ProcessStartInfo(Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.Windows), "explorer.exe"),
                "shell:::" + id) { UseShellExecute = true });
        }

        internal static void Start(string target)
        {
            Process.Start(new ProcessStartInfo(target) { UseShellExecute = true });
        }

        internal string ResolveShellPath()
        {
            IntPtr item;
            uint attributes;
            Marshal.ThrowExceptionForHR(SHParseDisplayName("shell:::" + id, IntPtr.Zero, out item, 0, out attributes));
            try
            {
                IntPtr path;
                Marshal.ThrowExceptionForHR(SHGetNameFromIDList(item, unchecked((uint)0x80058000), out path));
                try { return Marshal.PtrToStringUni(path); }
                finally { Marshal.FreeCoTaskMem(path); }
            }
            finally { Marshal.FreeCoTaskMem(item); }
        }

        public void Dispose()
        {
            if (registeredPath == null)
                return;

            string key = Classes + @"CLSID\" + id;
            using (var existing = Registry.CurrentUser.OpenSubKey(key))
                if (existing == null || !String.Equals(existing.GetValue(OwnerValue) as string, registeredPath, StringComparison.OrdinalIgnoreCase))
                    return;

            RemoveRegistration(key);
        }

        internal string RemoveSavedRegistration(string projectionDirectory, string icon)
        {
            string key = Classes + @"CLSID\" + id;
            string target;
            using (var existing = Registry.CurrentUser.OpenSubKey(key))
            {
                if (existing == null || !BelongsToClient(existing, Path.Combine(projectionDirectory, "entry"), icon))
                    return null;
                using (var properties = existing.OpenSubKey(@"Instance\InitPropertyBag"))
                    target = properties == null ? null : properties.GetValue("TargetFolderPath") as string;
            }
            if (String.IsNullOrEmpty(target) ||
                !String.Equals(Path.GetDirectoryName(target), projectionDirectory, StringComparison.OrdinalIgnoreCase))
                return null;
            RemoveRegistration(key);
            return target;
        }

        internal void RemoveSavedMirrorRegistration(string target, string icon)
        {
            string key = Classes + @"CLSID\" + id;
            using (var existing = Registry.CurrentUser.OpenSubKey(key))
            {
                if (existing == null || !String.Equals(existing.GetValue(OwnerValue) as string, target, StringComparison.OrdinalIgnoreCase) ||
                    !String.Equals(existing.GetValue(IconOwnerValue) as string, icon, StringComparison.OrdinalIgnoreCase))
                    return;
            }
            RemoveRegistration(key);
        }

        internal void ShowStatus(string icon)
        {
            if (registeredPath == null)
                return;
            Write(Classes + @"CLSID\" + id + @"\DefaultIcon", "", icon + ",0");
            NotifyShell();
        }

        private void RemoveRegistration(string key)
        {
            Registry.CurrentUser.DeleteSubKeyTree(DesktopNamespace + id, false);
            Registry.CurrentUser.DeleteSubKeyTree(key, false);
            using (var hidden = Registry.CurrentUser.OpenSubKey(HideDesktop, true))
                if (hidden != null)
                    hidden.DeleteValue(id, false);
            registeredPath = null;
            NotifyShell();
        }

        private static void Write(string key, string name, object value)
        {
            using (var entry = Registry.CurrentUser.CreateSubKey(key))
            {
                if (entry == null)
                    throw new UnauthorizedAccessException("Windows hat die Explorer-Einrichtung blockiert.");
                entry.SetValue(name, value);
            }
        }

        private static void NotifyShell()
        {
            SHChangeNotify(0x08000000, 0, IntPtr.Zero, IntPtr.Zero);
        }

        [DllImport("shell32.dll")]
        private static extern void SHChangeNotify(int change, uint flags, IntPtr item1, IntPtr item2);
        [DllImport("shell32.dll", CharSet = CharSet.Unicode)]
        private static extern int SHParseDisplayName(string name, IntPtr bindContext, out IntPtr item, uint flags, out uint attributes);
        [DllImport("shell32.dll")]
        private static extern int SHGetNameFromIDList(IntPtr item, uint format, out IntPtr name);
    }
}
