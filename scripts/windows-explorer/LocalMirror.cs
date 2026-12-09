using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Text;
using System.Threading;
using System.Web.Script.Serialization;

namespace Schooltool.Explorer
{
    internal sealed class LocalMirror
    {
        private readonly string statePath;
        private readonly JavaScriptSerializer json = new JavaScriptSerializer { MaxJsonLength = Int32.MaxValue };
        private State state;

        internal sealed class State
        {
            public string root { get; set; }
            public string connection { get; set; }
            public string revision { get; set; }
            public DateTime? checkedAt { get; set; }
            public bool inventoryVerified { get; set; }
            public Dictionary<string, LocalEntry> entries { get; set; }
        }

        internal sealed class LocalEntry
        {
            public bool directory { get; set; }
            public string remotePath { get; set; }
            public string version { get; set; }
            public string hash { get; set; }
            public long writtenAt { get; set; }
        }

        private sealed class RemoteEntry
        {
            internal string RemotePath;
            internal string LocalPath;
            internal ExplorerEntry Entry;
        }

        internal string Root { get { return state.root; } }

        internal static LocalMirror Load(string statePath, string identity, string token)
        {
            if (!File.Exists(statePath))
                return null;
            var mirror = new LocalMirror(statePath);
            mirror.state = mirror.json.Deserialize<State>(File.ReadAllText(statePath));
            if (mirror.state == null || mirror.state.entries == null)
                throw new IOException("Der lokale Schooltool-Stand konnte nicht gelesen werden.");
            if (mirror.state.connection == ConnectionKey(identity))
                return mirror;
            if (mirror.state.connection != ConnectionKey("device:" + token))
                return null;
            mirror.state.connection = ConnectionKey(identity);
            mirror.Save();
            return mirror;
        }

        internal static LocalMirror Create(string statePath, string identity, string folder)
        {
            string root = Path.GetFullPath(folder).TrimEnd(Path.DirectorySeparatorChar);
            if (!String.Equals(new DriveInfo(Path.GetPathRoot(folder)).DriveFormat, "NTFS", StringComparison.OrdinalIgnoreCase)
                || new DriveInfo(Path.GetPathRoot(folder)).DriveType != DriveType.Fixed
                || String.IsNullOrEmpty(Path.GetDirectoryName(root)))
                throw new IOException("Wähle einen leeren Ordner auf einem lokalen NTFS-Laufwerk.");
            CheckDirectory(root);
            if (Directory.EnumerateFileSystemEntries(root).Any())
                throw new IOException("Wähle für Schooltool einen leeren Ordner.");
            var mirror = new LocalMirror(statePath);
            mirror.state = new State {
                root = root,
                connection = ConnectionKey(identity),
                entries = new Dictionary<string, LocalEntry>(),
            };
            mirror.Save();
            return mirror;
        }

        private LocalMirror(string statePath) { this.statePath = statePath; }

        internal bool Refresh(ExplorerApi api, string token, ExplorerApi.StorageStatus status, bool force,
            CancellationToken cancellation, Action applying)
        {
            Func<string, string, long, int, byte[]> read =
                (path, version, offset, length) => api.Read(path, version, offset, length, token, cancellation);
            if (status.Revision == null)
                return Refresh((path, inspect) => api.List(path, token, inspect, cancellation), read, cancellation, applying);

            return RefreshInventory(status.Revision, force,
                inspect => api.List("", token, inspect, cancellation, recursive: true),
                () => api.Status(token, cancellation).GetAwaiter().GetResult().Revision,
                read, cancellation, applying);
        }

        internal bool RefreshInventory(string revision, bool force,
            Func<Action<ExplorerApi.StorageOperation>, List<ExplorerEntry>> inventory,
            Func<string> currentRevision, Func<string, string, long, int, byte[]> read,
            CancellationToken cancellation, Action applying)
        {
            CheckDirectory(Root);
            if (revision == "busy")
                return false;
            if (!force && state.inventoryVerified && state.revision == revision)
                return true;

            ExplorerApi.StorageOperation operation = null;
            Action<ExplorerApi.StorageOperation> inspect = status => {
                if (IsChanging(status) || (status == null ? "initial" : status.revision ?? "initial") != revision)
                    throw new StorageChangingException();
                operation = status;
            };
            Func<bool> stable = () => currentRevision() == revision;
            try
            {
                var folders = GroupInventory(inventory(inspect));
                var remote = new List<RemoteEntry>();
                ListTree("", "", (path, _) => folders[path], inspect, remote, cancellation);
                return stable() && Apply(remote, revision, true, operation, stable, read, cancellation, applying);
            }
            catch (StorageChangingException)
            {
                return false;
            }
        }

        internal bool Refresh(Func<string, Action<ExplorerApi.StorageOperation>, List<ExplorerEntry>> list,
            Func<string, string, long, int, byte[]> read, CancellationToken cancellation, Action applying)
        {
            CheckDirectory(Root);
            string revision = null;
            bool hasRevision = false;
            ExplorerApi.StorageOperation operation = null;
            Action<ExplorerApi.StorageOperation> inspect = status => {
                string current = status == null ? null : status.revision;
                if (IsChanging(status) || hasRevision && current != revision)
                    throw new StorageChangingException();
                revision = current;
                hasRevision = true;
                operation = status;
            };

            var remote = new List<RemoteEntry>();
            try
            {
                ListTree("", "", list, inspect, remote, cancellation);
                Func<bool> stable = () => { list("", inspect); return true; };
                return stable() && Apply(remote, revision, false, operation, stable, read, cancellation, applying);
            }
            catch (StorageChangingException)
            {
                return false;
            }
        }

        private bool Apply(List<RemoteEntry> remote, string revision, bool verified,
            ExplorerApi.StorageOperation operation, Func<bool> stillCurrent,
            Func<string, string, long, int, byte[]> read, CancellationToken cancellation, Action applying)
        {
            var managed = new Dictionary<string, LocalEntry>(state.entries, StringComparer.OrdinalIgnoreCase);
            var remotePaths = new HashSet<string>(remote.Select(entry => entry.LocalPath), StringComparer.OrdinalIgnoreCase);
            bool touched = false;
            bool complete = false;
            try
            {
                cancellation.ThrowIfCancellationRequested();
                touched = ApplyFolderRename(operation, remote, managed, remotePaths, applying);
                foreach (RemoteEntry item in remote)
                {
                    cancellation.ThrowIfCancellationRequested();
                    string destination = PhysicalPath(item.LocalPath);
                    LocalEntry installed;
                    managed.TryGetValue(item.LocalPath, out installed);
                    if (installed != null)
                        ApplyCasing(destination, applying);
                    if (item.Entry.directory)
                    {
                        if (!Directory.Exists(destination))
                        {
                            applying();
                            Directory.CreateDirectory(destination);
                            installed = new LocalEntry { directory = true };
                            touched = true;
                        }
                        // Existing local directories that were never created by this client stay unowned.
                        if (installed != null && installed.directory)
                        {
                            installed.remotePath = item.RemotePath;
                            Track(managed, item.LocalPath, installed);
                        }
                        else if (installed != null)
                        {
                            managed.Remove(item.LocalPath);
                            touched = true;
                        }
                    }
                    else
                    {
                        if (Directory.Exists(destination))
                        {
                            if (installed == null || !installed.directory || Directory.EnumerateFileSystemEntries(destination).Any())
                                throw new IOException("Ein lokaler Ordner belegt einen Schooltool-Dateinamen.");
                            Directory.Delete(destination);
                            managed.Remove(item.LocalPath);
                            touched = true;
                        }
                        var info = new FileInfo(destination);
                        if (installed == null || installed.version != item.Entry.version || !info.Exists ||
                            info.LastWriteTimeUtc.Ticks != installed.writtenAt || info.Length != item.Entry.bytes)
                        {
                            applying();
                            installed = Download(item, destination, installed, read, cancellation);
                            touched = true;
                        }
                        installed.remotePath = item.RemotePath;
                        Track(managed, item.LocalPath, installed);
                    }
                }

                if (!stillCurrent())
                    return false;
                foreach (var stale in managed.Where(entry => !remotePaths.Contains(entry.Key))
                    .OrderByDescending(entry => entry.Key.Length).ToArray())
                {
                    cancellation.ThrowIfCancellationRequested();
                    string oldPath = PhysicalPath(stale.Key);
                    if (stale.Value.directory)
                    {
                        if (Directory.Exists(oldPath) && !Directory.EnumerateFileSystemEntries(oldPath).Any())
                        {
                            applying();
                            Directory.Delete(oldPath);
                        }
                    }
                    else if (File.Exists(oldPath))
                    {
                        applying();
                        if (HashFile(oldPath) == stale.Value.hash)
                            File.Delete(oldPath);
                        else
                            File.Move(oldPath, ConflictPath(oldPath));
                    }
                    managed.Remove(stale.Key);
                    touched = true;
                }
                cancellation.ThrowIfCancellationRequested();
                complete = true;
                return true;
            }
            finally
            {
                if (complete || touched)
                {
                    // Track partially applied files so a later revision can safely remove them.
                    state.entries = managed;
                    state.revision = complete ? revision : null;
                    state.inventoryVerified = complete && verified;
                    if (complete)
                        state.checkedAt = DateTime.UtcNow;
                    Save();
                }
            }
        }

        private bool ApplyFolderRename(ExplorerApi.StorageOperation operation, List<RemoteEntry> remote,
            Dictionary<string, LocalEntry> managed, HashSet<string> remotePaths, Action applying)
        {
            if (operation == null || operation.phase != "done" || operation.action != "rename" ||
                String.IsNullOrEmpty(operation.source) || String.IsNullOrEmpty(operation.target))
                return false;

            var target = remote.FirstOrDefault(entry => entry.Entry.directory && entry.RemotePath == operation.target);
            if (target == null)
                return false;

            string originalRelative = operation.source.Replace('/', Path.DirectorySeparatorChar);
            string source = managed.Where(entry => entry.Value.directory &&
                (entry.Value.remotePath == operation.source || entry.Value.remotePath == null && entry.Key == originalRelative))
                .Select(entry => entry.Key).FirstOrDefault();
            if (source == null || remotePaths.Contains(source))
                return false;

            string oldPath = PhysicalPath(source);
            string newPath = PhysicalPath(target.LocalPath);
            if (!Directory.Exists(oldPath) || Directory.Exists(newPath) || File.Exists(newPath)
                || !Directory.Exists(Path.GetDirectoryName(newPath)))
                return false;

            string prefix = source + Path.DirectorySeparatorChar;
            var moved = managed.Where(entry => entry.Key == source ||
                entry.Key.StartsWith(prefix, StringComparison.OrdinalIgnoreCase)).ToArray();
            applying();
            Directory.Move(oldPath, newPath);
            foreach (var entry in moved)
            {
                managed.Remove(entry.Key);
                managed.Add(target.LocalPath + entry.Key.Substring(source.Length), entry.Value);
            }
            return true;
        }

        private static bool IsChanging(ExplorerApi.StorageOperation status)
        {
            return status != null && (status.busy || status.phase == "working" || status.phase == "copy" ||
                status.phase == "delete" || status.phase == "unavailable");
        }

        private static void Track(Dictionary<string, LocalEntry> managed, string name, LocalEntry entry)
        {
            managed.Remove(name);
            managed.Add(name, entry);
        }

        private static Dictionary<string, List<ExplorerEntry>> GroupInventory(List<ExplorerEntry> entries)
        {
            var folders = new Dictionary<string, List<ExplorerEntry>>(StringComparer.Ordinal) {
                { "", new List<ExplorerEntry>() }
            };
            foreach (ExplorerEntry entry in entries)
            {
                string path = "";
                string[] parts = (entry.name ?? "").Split('/');
                for (int i = 0; i < parts.Length; i++)
                {
                    string name = parts[i];
                    if (name.Length == 0)
                        throw new IOException("Schooltool hat einen ungültigen Eintrag geliefert.");
                    string next = path.Length == 0 ? name : path + "/" + name;
                    if (i < parts.Length - 1 || entry.directory)
                    {
                        if (!folders.ContainsKey(next))
                        {
                            folders[path].Add(new ExplorerEntry { name = name, directory = true });
                            folders.Add(next, new List<ExplorerEntry>());
                        }
                    }
                    else
                        folders[path].Add(new ExplorerEntry { name = name, bytes = entry.bytes, version = entry.version });
                    path = next;
                }
            }
            return folders;
        }

        private static void ListTree(string path, string localPath, Func<string, Action<ExplorerApi.StorageOperation>, List<ExplorerEntry>> list,
            Action<ExplorerApi.StorageOperation> inspect, List<RemoteEntry> remote, CancellationToken cancellation)
        {
            cancellation.ThrowIfCancellationRequested();
            var entries = list(path, inspect).OrderBy(entry => entry.name, StringComparer.Ordinal).ToList();
            var existing = new HashSet<string>(entries.Where(entry => CloudProjection.IsWindowsName(entry.name))
                .Select(entry => entry.name), StringComparer.OrdinalIgnoreCase);
            var used = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
            var distinct = new HashSet<string>(StringComparer.Ordinal);
            foreach (ExplorerEntry entry in entries)
            {
                if (String.IsNullOrEmpty(entry.name) || entry.name == "." || entry.name == ".." ||
                    entry.name.IndexOfAny(new[] { '/', '\\', '\0' }) >= 0 || !distinct.Add((entry.directory ? "d:" : "f:") + entry.name) ||
                    !entry.directory && (entry.bytes < 0 || String.IsNullOrEmpty(entry.version)))
                    throw new IOException("Schooltool hat einen ungültigen Eintrag geliefert.");

                string fullRemote = path.Length == 0 ? entry.name : path + "/" + entry.name;
                string name = CloudProjection.IsWindowsName(entry.name) && used.Add(entry.name)
                    ? entry.name : CloudProjection.AvailableWindowsName(entry, fullRemote, used, existing);
                string fullLocal = Path.Combine(localPath, name);
                remote.Add(new RemoteEntry { RemotePath = fullRemote, LocalPath = fullLocal, Entry = entry });
                if (entry.directory)
                    ListTree(fullRemote, fullLocal, list, inspect, remote, cancellation);
            }
        }

        private static LocalEntry Download(RemoteEntry item, string target, LocalEntry previous,
            Func<string, string, long, int, byte[]> read, CancellationToken cancellation)
        {
            string temp = Path.Combine(Path.GetDirectoryName(target), ".schooltool-" + Guid.NewGuid().ToString("N") + ".part");
            try
            {
                using (var stream = new FileStream(temp, FileMode.CreateNew, FileAccess.Write, FileShare.None))
                {
                    long bytes = item.Entry.bytes;
                    for (long offset = 0; offset < bytes;)
                    {
                        cancellation.ThrowIfCancellationRequested();
                        int length = (int)Math.Min(bytes - offset, 4L * 1024 * 1024);
                        byte[] chunk = read(item.RemotePath, item.Entry.version, offset, length);
                        if (chunk.Length != length)
                            throw new IOException("Eine Schooltool-Datei wurde unvollständig geladen.");
                        stream.Write(chunk, 0, length);
                        offset += length;
                    }
                }
                cancellation.ThrowIfCancellationRequested();
                string hash = HashFile(temp);
                if (File.Exists(target))
                {
                    string localHash = HashFile(target);
                    if (previous == null || localHash != hash)
                    {
                        string backup = previous != null && previous.hash == localHash ? null : ConflictPath(target);
                        File.Replace(temp, target, backup);
                    }
                }
                else
                    File.Move(temp, target);
                return new LocalEntry { version = item.Entry.version, hash = hash, writtenAt = File.GetLastWriteTimeUtc(target).Ticks };
            }
            finally { File.Delete(temp); }
        }

        private string PhysicalPath(string relative)
        {
            string path = Root;
            foreach (string part in relative.Split(Path.DirectorySeparatorChar))
            {
                if (!CloudProjection.IsWindowsName(part))
                    throw new IOException("Ein lokaler Pfad ist ungültig.");
                path = Path.Combine(path, part);
                EnsureNoRedirect(path);
            }
            return path;
        }

        private static void CheckDirectory(string path)
        {
            var directory = new DirectoryInfo(path);
            if (!directory.Exists)
                throw new IOException("Der lokale Schooltool-Ordner ist nicht verfügbar.");
            for (; directory != null; directory = directory.Parent)
                EnsureNoRedirect(directory.FullName);
        }

        private static void EnsureNoRedirect(string path)
        {
            try
            {
                if ((File.GetAttributes(path) & FileAttributes.ReparsePoint) != 0)
                    throw new IOException("Der lokale Schooltool-Ordner enthält eine Verknüpfung oder einen Platzhalter.");
            }
            catch (FileNotFoundException) { }
            catch (DirectoryNotFoundException) { }
        }

        private static string ConflictPath(string path)
        {
            string name = Path.GetFileNameWithoutExtension(path);
            name = name.Substring(0, Math.Min(120, name.Length));
            return Path.Combine(Path.GetDirectoryName(path), name + " (lokale Kopie " +
                Guid.NewGuid().ToString("N").Substring(0, 12) + ")" + Path.GetExtension(path));
        }

        private static void ApplyCasing(string target, Action applying)
        {
            if (!File.Exists(target) && !Directory.Exists(target))
                return;
            string name = Path.GetFileName(target);
            string previous = Directory.EnumerateFileSystemEntries(Path.GetDirectoryName(target), name)
                .FirstOrDefault(path => String.Equals(Path.GetFileName(path), name, StringComparison.OrdinalIgnoreCase));
            if (previous != null && !String.Equals(previous, target, StringComparison.Ordinal))
            {
                applying();
                if (!MoveFileEx(previous, target, 0))
                    throw new IOException("Die Schreibweise eines lokalen Namens konnte nicht übernommen werden.");
            }
        }

        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool MoveFileEx(string existingPath, string newPath, int flags);

        private static string ConnectionKey(string identity)
        {
            using (var hash = SHA256.Create())
                return Convert.ToBase64String(hash.ComputeHash(Encoding.UTF8.GetBytes(BuildSettings.Origin + "\n" + identity)));
        }

        private static string HashFile(string path)
        {
            using (var stream = File.OpenRead(path))
            using (var hash = SHA256.Create())
                return Convert.ToBase64String(hash.ComputeHash(stream));
        }

        private void Save()
        {
            string temp = statePath + ".tmp";
            File.WriteAllText(temp, json.Serialize(state), new UTF8Encoding(false));
            if (File.Exists(statePath))
                File.Replace(temp, statePath, null);
            else
                File.Move(temp, statePath);
        }

        private sealed class StorageChangingException : Exception { }
    }
}
