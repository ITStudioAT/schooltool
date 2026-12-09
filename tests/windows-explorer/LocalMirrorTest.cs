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
            string renameSource = null;
            string renameTarget = null;
            bool busy = false;
            bool interruptAfterListing = false;
            byte[] content = Encoding.UTF8.GetBytes("Synthetische Office-Datei");
            const string Identity = "storage:test";
            var mirror = LocalMirror.Create(statusPath, Identity, root);

            Func<string, Action<ExplorerApi.StorageOperation>, List<ExplorerEntry>> list = (path, inspect) => {
                inspect(new ExplorerApi.StorageOperation { revision = revision, busy = busy,
                    phase = busy ? "copy" : "done", action = "rename", source = renameSource, target = renameTarget });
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
            renameSource = "Oberordner";
            renameTarget = directory;
            string newDirectory = Path.Combine(root, directory);
            Assert(mirror.Refresh(list, (path, version, offset, length) => {
                    throw new InvalidOperationException("Unchanged files must not be downloaded again to rename a folder.");
                }, CancellationToken.None, () => {
                    Assert(!Directory.Exists(originalDirectory) || !Directory.Exists(newDirectory),
                        "A refresh must not show both names at once.");
                }) && File.Exists(syncedPath()) && !Directory.Exists(originalDirectory),
                "The renamed folder must replace the old view.");
            renameSource = null;
            renameTarget = null;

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

            TestRevisionInventory(work);
            Console.WriteLine("Local mirror checks passed.");
        }

        private static void TestRevisionInventory(string work)
        {
            string root = Directory.CreateDirectory(Path.Combine(work, "inventory")).FullName;
            string statePath = Path.Combine(work, "inventory.json");
            string revision = "first";
            string remotePath = "Alt/Unterordner/Datei.txt";
            byte[] content = Encoding.UTF8.GetBytes("Synthetische Datei");
            var mirror = LocalMirror.Create(statePath, "storage:test", root);
            int calls = 0;
            int checks = 0;
            bool changeDuringApply = false;
            Func<Action<ExplorerApi.StorageOperation>, List<ExplorerEntry>> inventory = inspect => {
                calls++;
                inspect(new ExplorerApi.StorageOperation { revision = revision });
                return remotePath == null ? new List<ExplorerEntry>() : new List<ExplorerEntry> {
                    new ExplorerEntry { name = remotePath, bytes = content.Length, version = revision }
                };
            };
            Func<string> current = () => ++checks == 2 && changeDuringApply ? "newer" : revision;
            Func<string, string, long, int, byte[]> read = (path, version, offset, length) =>
                content.Skip((int)offset).Take(length).ToArray();
            Func<bool> sync = () => {
                checks = 0;
                return mirror.RefreshInventory(revision, false, inventory, current, read, CancellationToken.None, () => { });
            };

            Assert(sync() && calls == 1, "The first inventory must be loaded.");
            Assert(sync() && calls == 1, "An unchanged revision must not list or download files.");
            string oldFolder = Path.Combine(root, "Alt");
            string partialFolder = Path.Combine(root, "Zwischenstand");
            remotePath = "Zwischenstand/Unterordner/Datei.txt";
            revision = "second";
            changeDuringApply = true;
            Assert(!sync() && Directory.Exists(oldFolder) && Directory.Exists(partialFolder),
                "A change during download must not delete the previous inventory.");

            mirror = LocalMirror.Load(statePath, "storage:test", "synthetic");
            remotePath = "Neu/Unterordner/Datei.txt";
            revision = "third";
            changeDuringApply = false;
            Assert(sync() && !Directory.Exists(oldFolder) && !Directory.Exists(partialFolder) &&
                File.Exists(Path.Combine(root, "Neu", "Unterordner", "Datei.txt")),
                "After a restart the new inventory must replace both previous and partially applied projections.");

            string local = Path.Combine(root, "Neu", "Unterordner", "Lokale-Kopie.txt");
            File.WriteAllText(local, "unabhängige lokale Kopie");
            string projected = Path.Combine(root, "Neu", "Unterordner", "Datei.txt");
            remotePath = null;
            revision = "fourth";
            Assert(sync() && !File.Exists(projected) && File.ReadAllText(local) == "unabhängige lokale Kopie",
                "A recursive remote deletion must preserve local copies.");
        }
    }
}
