using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Text;
using System.Threading;

namespace Schooltool.Explorer
{
    internal static class LocalMirrorTest
    {
        private static void Assert(bool condition, string message)
        {
            if (!condition)
                throw new InvalidOperationException(message);
        }

        private static void Main(string[] args)
        {
            string work = Path.GetFullPath(args[0]);
            string root = Directory.CreateDirectory(Path.Combine(work, "files")).FullName;
            string statusPath = Path.Combine(work, "status.json");
            string directory = "Oberordner";
            string file = "Vorlage.txt";
            string revision = "initial";
            bool busy = false;
            bool interruptAfterListing = false;
            byte[] content = Encoding.UTF8.GetBytes("Synthetische Office-Datei");
            const string Identity = "storage:test";
            var mirror = LocalMirror.Create(statusPath, Identity, root);

            Func<string, Action<ExplorerApi.StorageOperation>, List<ExplorerEntry>> list = (path, inspect) => {
                inspect(new ExplorerApi.StorageOperation { revision = revision, busy = busy });
                if (path.Length == 0)
                    return new List<ExplorerEntry> { new ExplorerEntry { name = directory, directory = true } };
                if (interruptAfterListing)
                    revision = "changed";
                return new List<ExplorerEntry> { new ExplorerEntry { name = file, bytes = content.Length, version = "version-1" } };
            };
            Func<string, string, long, int, byte[]> read = (path, version, offset, length) =>
                content.Skip((int)offset).Take(length).ToArray();
            Func<bool> sync = () => mirror.Refresh(list, read, CancellationToken.None, () => { });
            Func<string> syncedPath = () => Path.Combine(root, directory, file);

            Assert(sync() && File.ReadAllBytes(syncedPath()).SequenceEqual(content), "The data must exist offline.");
            Assert(LocalMirror.Load(statusPath, Identity, "new-device-token").Root == root, "The selected folder survives a reconnect.");
            Assert(LocalMirror.Load(statusPath, "storage:other", "different-token") == null, "Another scope cannot reuse that folder.");

            string originalDirectory = Path.Combine(root, directory);
            busy = true;
            directory = "Materialien";
            revision = "working";
            Assert(!sync() && Directory.Exists(originalDirectory) && !Directory.Exists(Path.Combine(root, directory)),
                "A running OVH operation must not touch the previous local snapshot.");

            busy = false;
            revision = "done";
            Assert(sync() && File.Exists(syncedPath()) && !Directory.Exists(originalDirectory), "The renamed folder must replace the old view.");

            string oldFile = syncedPath();
            File.WriteAllText(oldFile, "Lokale Bearbeitung");
            file = "Neu.txt";
            revision = "file-renamed";
            Assert(sync() && File.ReadAllBytes(syncedPath()).SequenceEqual(content) && !File.Exists(oldFile),
                "A remote filename change must reach the local folder.");
            Assert(Directory.EnumerateFiles(Path.Combine(root, directory), "*lokale Kopie*").Any(path =>
                File.ReadAllText(path) == "Lokale Bearbeitung"), "Overlapping local data must be retained.");

            string previousName = syncedPath();
            file = "neu.txt";
            revision = "case";
            Assert(sync() && Directory.EnumerateFiles(Path.Combine(root, directory)).Contains(syncedPath(), StringComparer.Ordinal),
                "A case-only filename change must be applied on NTFS.");

            file = "Letzte-Version.txt";
            revision = "before";
            interruptAfterListing = true;
            Assert(!sync() && File.Exists(previousName), "An inventory whose revision changed must not remove previous files.");

            Console.WriteLine("Local mirror checks passed.");
        }
    }
}
