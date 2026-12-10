using System;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using System.Windows.Forms;

namespace Schooltool.Explorer
{
    internal static class Program
    {
        private const string OpenCommand = "schooltool-explorer:open";
        private const string ReconnectCommand = "schooltool-explorer:reconnect";
        internal const string RemoveExplorerEntryCommand = "--remove-explorer-entry";
#if SCHOOLTOOL_MANAGED_PACKAGE
        private const string Instance = @"Local\SchooltoolExplorer-421388ec-0410-434d-85d5-bd2ace7c0e67-managed";
        private const string ProfileFolder = "WindowsExplorerManaged";
#else
        private const string Instance = @"Local\SchooltoolExplorer-421388ec-0410-434d-85d5-bd2ace7c0e67";
        private const string ProfileFolder = "WindowsExplorer";
#endif
        private static readonly string InstallDirectory = Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "Schooltool", ProfileFolder);

        [STAThread]
        private static void Main(string[] args)
        {
#if SCHOOLTOOL_MANAGED_PACKAGE
            int packageNameLength = 0;
            if (GetCurrentPackageFullName(ref packageNameLength, IntPtr.Zero) != 122) // ERROR_INSUFFICIENT_BUFFER for an installed package
            {
                MessageBox.Show("Öffne Schooltool über die von deiner Schul-IT bereitgestellte Windows-App.",
                    "Schooltool", MessageBoxButtons.OK, MessageBoxIcon.Information);
                return;
            }
#endif
            if (args.Length != 0 && args[0] == RemoveExplorerEntryCommand)
            {
                Guid entryId;
                if (args.Length == 2 && Guid.TryParseExact(args[1], "B", out entryId))
                    RequestEntryRemoval(entryId);
                return;
            }

            bool reconnect = args.Length == 1 && String.Equals(args[0], ReconnectCommand, StringComparison.OrdinalIgnoreCase);
            if (args.Length != 0 && !reconnect && (args.Length != 1 || !String.Equals(args[0], OpenCommand, StringComparison.OrdinalIgnoreCase)))
                return;

            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);
            try
            {
#if !SCHOOLTOOL_MANAGED_PACKAGE
                string executable = Path.Combine(InstallDirectory, "Schooltool-Explorer.exe");
                if (!String.Equals(Application.ExecutablePath, executable, StringComparison.OrdinalIgnoreCase))
                {
                    if (args.Length != 0)
                        return;
                    Install(executable);
                    return;
                }
#endif

                bool newInstance;
                using (var mutex = new Mutex(true, Instance, out newInstance))
                using (var open = new EventWaitHandle(false, EventResetMode.AutoReset, Instance + "-open"))
                {
                    if (!newInstance)
                    {
                        open.Set();
                        return;
                    }

#if SCHOOLTOOL_MANAGED_PACKAGE
                    Directory.CreateDirectory(InstallDirectory);
                    File.Copy(Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "schooltool.ico"),
                        Path.Combine(InstallDirectory, "schooltool.ico"), true);
#endif
                    open.Set();
                    Application.Run(new Session(open, InstallDirectory));
                    mutex.ReleaseMutex();
                }
            }
            catch (Exception exception)
            {
                ShowError(exception);
            }
        }

        private static string RemovalRequestName(Guid entryId)
        {
            return Instance + "-remove-" + entryId.ToString("N");
        }

        private static void RequestEntryRemoval(Guid entryId)
        {
            // Explorer may retain an old menu after a refresh. Only the matching live projection can act on its command.
            EventWaitHandle request;
            if (EventWaitHandle.TryOpenExisting(RemovalRequestName(entryId), out request))
            {
                using (request)
                    request.Set();
            }
        }

#if SCHOOLTOOL_MANAGED_PACKAGE
        private static string RemovalExecutable
        {
            get { return Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
                "Microsoft", "WindowsApps", "Schooltool-Explorer-Manage.exe"); }
        }

        [DllImport("kernel32.dll", CharSet = CharSet.Unicode)]
        private static extern int GetCurrentPackageFullName(ref int packageNameLength, IntPtr packageName);
#else
        private static string RemovalExecutable { get { return Application.ExecutablePath; } }

        private static void Install(string executable)
        {
            if (MessageBox.Show("Schooltool für dieses Windows-Benutzerkonto einrichten?\n\n" + BuildSettings.Origin,
                "Schooltool", MessageBoxButtons.OKCancel, MessageBoxIcon.Question) != DialogResult.OK)
                return;

            while (true)
            {
                bool exclusive;
                using (var mutex = new Mutex(true, Instance, out exclusive))
                {
                    if (exclusive)
                    {
                        try { InstallFiles(executable); }
                        finally { mutex.ReleaseMutex(); }
                    }
                }
                if (exclusive)
                    break;

                if (MessageBox.Show("Schooltool läuft noch im Windows-Infobereich. Wähle dort am Schooltool-Symbol „Beenden“ und klicke dann hier auf „Wiederholen“.",
                    "Schooltool-Update wartet", MessageBoxButtons.RetryCancel, MessageBoxIcon.Information) != DialogResult.Retry)
                    return;
            }

            try
            {
                using (var installed = Process.Start(new ProcessStartInfo(executable) { UseShellExecute = false }))
                    if (installed == null)
                        throw new IOException("Schooltool did not start.");
            }
            catch (Exception exception)
            {
                throw new SetupException("Schooltool wurde installiert, konnte aber nicht gestartet werden. Öffne Schooltool erneut.", exception);
            }
        }

        private static void InstallFiles(string executable)
        {
            string icon = Path.Combine(InstallDirectory, "schooltool.ico");
            string suffix = ".update-" + Guid.NewGuid().ToString("N");
            string stagedExecutable = executable + suffix;
            string stagedIcon = icon + suffix;
            string step = "Die Windows-Verknüpfung konnte nicht geprüft werden.";
            const string update = "Die Schooltool-Programmdatei konnte nicht aktualisiert werden.";
            try
            {
                if (ExplorerShell.HandlerConflicts(executable))
                    throw new SetupException("Windows hat bereits einen anderen Schooltool-Client für diese Verknüpfung registriert.");

                step = "Das Installationspaket konnte nicht vorbereitet werden. Entpacke das ZIP vollständig und prüfe den Zugriff auf deinen Windows-Benutzerordner.";
                Directory.CreateDirectory(InstallDirectory);
                File.Copy(Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "schooltool.ico"), stagedIcon);
                File.Copy(Application.ExecutablePath, stagedExecutable);

                step = update;
                InstallFile(stagedExecutable, executable);
                step = "Das Schooltool-Symbol konnte nicht gespeichert werden.";
                InstallFile(stagedIcon, icon);
                step = "Die Windows-Verknüpfung für Schooltool konnte nicht eingerichtet werden.";
                ExplorerShell.InstallHandler(executable);
            }
            catch (SetupException) { throw; }
            catch (Exception exception)
            {
                if (step == update && (exception.HResult == unchecked((int)0x80070020) ||
                    exception.HResult == unchecked((int)0x80070021) || exception.HResult == unchecked((int)0x80070497)))
                    step = "Windows verwendet die Schooltool-Programmdatei noch. Beende Schooltool im Infobereich und öffne das Setup erneut.";
                throw new SetupException(step, exception);
            }
            finally
            {
                DeleteStagedFile(stagedExecutable);
                DeleteStagedFile(stagedIcon);
            }
        }

        private static void InstallFile(string staged, string destination)
        {
            if (File.Exists(destination))
                File.Replace(staged, destination, null);
            else
                File.Move(staged, destination);
        }

        private static void DeleteStagedFile(string path)
        {
            try { File.Delete(path); }
            catch (IOException) { }
            catch (UnauthorizedAccessException) { }
        }
#endif

        private sealed class SetupException : IOException
        {
            internal SetupException(string message, Exception inner = null) : base(message, inner) { }
        }

        private static void ShowError(Exception exception)
        {
            MessageBox.Show(ErrorMessage(exception), "Schooltool", MessageBoxButtons.OK, MessageBoxIcon.Warning);
        }

        internal static string ErrorMessage(Exception exception)
        {
            if (exception is ExplorerRequestException || exception is SetupException)
                return exception.Message;
            if (exception is UnauthorizedAccessException || exception.HResult == unchecked((int)0x80070005) ||
                exception.HResult == unchecked((int)0x800704ec))
                return "Windows hat die Explorer-Einrichtung blockiert. Die Schul-IT kann einen signierten, freigegebenen Client bereitstellen.";
            if (exception is DllNotFoundException || exception is EntryPointNotFoundException ||
                exception.HResult == unchecked((int)0x80070032))
                return "Windows Cloud Files ist auf diesem Gerät nicht verfügbar.";
            return "Schooltool konnte die Verbindung zum Windows-Explorer nicht öffnen. Prüfe die Verbindung und starte die Einrichtung erneut.";
        }

        private sealed class Session : ApplicationContext
        {
            private static readonly Guid LegacyExplorerId = new Guid("a60e43f0-a041-41db-b107-61a298b48560");
            private const string DisconnectedText = "Windows-Verbindung getrennt";
            private readonly string directory;
            private readonly string tokenPath;
            private readonly string accessProblemPath;
            private readonly string explorerEntryPath;
            private readonly string mirrorStatePath;
            private readonly NotifyIcon tray;
            private readonly EventWaitHandle open;
            private readonly ToolStripMenuItem reconnectItem;
            private readonly System.Windows.Forms.Timer timer;
            private readonly ExplorerApi api;
            private LocalMirror mirror;
            private CancellationTokenSource mirrorCancellation;
            private Task mirrorCheck;
            private Icon readyIcon;
            private Icon pendingIcon;
            private readonly Icon logoIcon;
            private bool? readyStatus;
            private ExplorerShell shell;
            private EventWaitHandle removalRequest;
            private string connectedRoot;
            private Exception lastFailure;
            private bool busy;
            private bool checkingAccess;
            private bool exiting;
            private bool forceMirrorRefresh;
            private DateTime nextAccessCheck;
            private DateTime nextLegacyRefresh;

            internal Session(EventWaitHandle open, string directory)
            {
                this.directory = directory;
                this.open = open;
                tokenPath = Path.Combine(directory, "connection.dat");
                accessProblemPath = Path.Combine(directory, "connection-state.txt");
                explorerEntryPath = Path.Combine(directory, "explorer-entry.txt");
                mirrorStatePath = Path.Combine(directory, "status.json");
                CleanPreviousExplorerEntries();
                api = new ExplorerApi(exception => Interlocked.Exchange(ref lastFailure, exception));
                var menu = new ContextMenuStrip();
                menu.Items.Add("Schooltool öffnen", null, (sender, args) => Open());
                reconnectItem = new ToolStripMenuItem("Erneut verbinden", null, (sender, args) => Open());
                reconnectItem.Visible = File.Exists(accessProblemPath);
                menu.Items.Add(reconnectItem);
                menu.Items.Add("Ansicht aktualisieren", null, (sender, args) => Refresh());
                menu.Items.Add("Verbindung verwalten", null, (sender, args) => ExplorerShell.Start(BuildSettings.SetupUrl));
                menu.Items.Add("Schooltool-Verknüpfung entfernen", null, (sender, args) => Disconnect());
                menu.Items.Add("Beenden", null, (sender, args) => ExitThread());
                logoIcon = new Icon(Path.Combine(directory, "schooltool.ico"));
                tray = new NotifyIcon {
                    Text = "Schooltool",
                    Icon = logoIcon,
                    ContextMenuStrip = menu,
                    Visible = true
                };
                tray.DoubleClick += (sender, args) => Open();
                readyIcon = StatusIcon(logoIcon, true);
                pendingIcon = StatusIcon(logoIcon, false);
                SaveIcon(readyIcon, "schooltool-aktuell.ico");
                SaveIcon(pendingIcon, "schooltool-wartet.ico");

                timer = new System.Windows.Forms.Timer { Interval = 300 };
                timer.Tick += (sender, args) => UpdateSession();
                timer.Start();
            }

            private void UpdateSession()
            {
                if (busy)
                    return;
                if (removalRequest != null && removalRequest.WaitOne(0))
                {
                    Disconnect();
                    return;
                }

                var failure = Interlocked.Exchange(ref lastFailure, null);
                var accessFailure = failure as ExplorerRequestException;
                if (mirror != null && accessFailure != null && accessFailure.IsUnauthorized)
                    RejectAccess(accessFailure);
                else if (failure != null)
                    tray.ShowBalloonTip(5000, "Schooltool", ErrorMessage(failure), ToolTipIcon.Warning);

                if (open.WaitOne(0))
                    Open();
                else if (mirror != null && !checkingAccess && DateTime.UtcNow >= nextAccessCheck)
                    CheckAccess();
            }

            private async Task CheckMirror(ExplorerApi.StorageStatus status)
            {
                var active = mirror;
                var cancellation = mirrorCancellation.Token;
                string token = api.Token;
                bool force = forceMirrorRefresh;
                forceMirrorRefresh = false;
                bool current = false;
                IProgress<bool> progress = new Progress<bool>(_ => {
                    if (!exiting && mirror == active && !cancellation.IsCancellationRequested)
                        SetMirrorStatus(false, "Dateien werden aktualisiert");
                });
                try
                {
                    current = await Task.Run(() => {
                        bool announced = false;
                        return active.Refresh(api, token, status, force, cancellation, () => {
                            if (announced)
                                return;
                            announced = true;
                            progress.Report(false);
                        });
                    });
                    if (mirror == active && !exiting)
                        SetMirrorStatus(current, current ? "Aktuell" : "Wartet auf den OVH-Speicher");
                }
                catch (ExplorerRequestException failure)
                {
                    if (mirror != active || exiting)
                        return;
                    if (failure.IsUnauthorized && !busy)
                        RejectAccess(failure);
                    else
                        SetMirrorStatus(false, failure.RequiresRefresh ? "Änderung wird erneut geprüft" : "Abgleich wird erneut versucht");
                }
                catch (Exception)
                {
                    if (mirror == active && !exiting && !cancellation.IsCancellationRequested)
                        SetMirrorStatus(false, "Abgleich fehlerhaft – lokalen Ordner prüfen");
                }
                finally
                {
                    if (mirror == active)
                    {
                        forceMirrorRefresh |= force && !current;
                        if (status.Revision == null)
                            nextLegacyRefresh = DateTime.UtcNow.AddSeconds(15);
                    }
                }
            }

            private void SetMirrorStatus(bool current, string label)
            {
                tray.Text = "Schooltool – " + label;
                if (readyStatus == current)
                    return;
                tray.Icon = current ? readyIcon : pendingIcon;
                shell.ShowStatus(Path.Combine(directory, current ? "schooltool-aktuell.ico" : "schooltool-wartet.ico"));
                readyStatus = current;
            }

            private void SaveIcon(Icon icon, string name)
            {
                using (var stream = new FileStream(Path.Combine(directory, name), FileMode.Create, FileAccess.Write))
                    icon.Save(stream);
            }

            private static Icon StatusIcon(Icon source, bool ready)
            {
                using (var bitmap = new Bitmap(32, 32))
                using (var graphics = Graphics.FromImage(bitmap))
                using (var background = new SolidBrush(ready ? Color.SeaGreen : Color.DarkOrange))
                using (var line = new Pen(Color.White, 2.5f))
                {
                    graphics.SmoothingMode = System.Drawing.Drawing2D.SmoothingMode.AntiAlias;
                    graphics.DrawIcon(source, new Rectangle(0, 0, 30, 30));
                    graphics.FillEllipse(background, 13, 13, 19, 19);
                    if (ready)
                        graphics.DrawLines(line, new[] { new Point(17, 22), new Point(21, 26), new Point(28, 19) });
                    else
                    {
                        graphics.DrawArc(line, 17, 17, 11, 11, 30, 265);
                        graphics.DrawLines(line, new[] { new Point(19, 17), new Point(23, 18), new Point(20, 21) });
                    }
                    IntPtr handle = bitmap.GetHicon();
                    try { return (Icon)Icon.FromHandle(handle).Clone(); }
                    finally { DestroyIcon(handle); }
                }
            }

            [DllImport("user32.dll")]
            private static extern bool DestroyIcon(IntPtr icon);

            private async void CheckAccess()
            {
                checkingAccess = true;
                var active = mirror;
                var cancellation = mirrorCancellation.Token;
                string token = api.Token;
                try
                {
                    ExplorerApi.StorageStatus status = await api.Status(token, cancellation);
                    if (exiting || mirror != active || busy)
                        return;
                    if (status.Revision == "busy")
                        SetMirrorStatus(false, "Wartet auf den OVH-Speicher");
                    else if ((mirrorCheck == null || mirrorCheck.IsCompleted) &&
                        (status.Revision != null || forceMirrorRefresh || DateTime.UtcNow >= nextLegacyRefresh))
                        mirrorCheck = CheckMirror(status);
                }
                catch (ExplorerRequestException exception)
                {
                    if (!exiting && mirror == active && exception.IsUnauthorized)
                    {
                        if (!busy)
                            RejectAccess(exception);
                    }
                    else if (!exiting && mirror == active)
                    {
                        SetMirrorStatus(false, "Zugriff konnte nicht geprüft werden");
                    }
                }
                catch (Exception)
                {
                    if (!exiting && mirror == active && !cancellation.IsCancellationRequested)
                        SetMirrorStatus(false, "Zugriff konnte nicht geprüft werden");
                }
                finally
                {
                    checkingAccess = false;
                    if (mirror == active)
                        nextAccessCheck = DateTime.UtcNow.AddSeconds(4);
                }
            }

            private async void Open(bool refresh = false)
            {
                if (busy)
                    return;
                busy = true;
                try
                {
                    string token = ReadToken();
                    string identity = null;
                    if (token != null)
                    {
                        api.Token = token;
                        try { identity = await api.CheckAccess(token); }
                        catch (ExplorerRequestException exception)
                        {
                            if (!exception.IsUnauthorized)
                                throw;
                            RejectAccess(exception, showHint: false);
                            token = null;
                        }
                    }

                    if (token == null)
                    {
                        using (var dialog = new PairDialog(api))
                        {
                            DialogResult result = dialog.ShowDialog();
                            open.Reset(); // Coalesce launches received while the same code was on screen.
                            if (result != DialogResult.OK)
                                return;
                            token = dialog.Token;
                        }

                        try
                        {
                            identity = await api.CheckAccess(token);
                            CloseProjection();
                            SaveToken(token);
                        }
                        catch
                        {
                            ExplorerApi.DeleteConnectionKey(token);
                            throw;
                        }
                        File.Delete(accessProblemPath);
                        reconnectItem.Visible = false;
                        api.Token = token;
                    }

                    if (mirror == null)
                    {
                        if (mirrorCheck != null)
                            await mirrorCheck;
                        var selected = LocalMirror.Load(mirrorStatePath, identity, token);
                        if (selected == null)
                        {
                            using (var chooser = new FolderBrowserDialog {
                                Description = "Wähle einmal einen leeren Ordner für deine lokalen Schooltool-Dateien.",
                                RootFolder = Environment.SpecialFolder.Desktop,
                                SelectedPath = Environment.GetFolderPath(Environment.SpecialFolder.MyDocuments),
                                ShowNewFolderButton = true,
                            })
                            {
                                if (chooser.ShowDialog() != DialogResult.OK)
                                    return;
                                selected = LocalMirror.Create(mirrorStatePath, identity, chooser.SelectedPath);
                            }
                        }
                        ConnectMirror(selected);
                    }
                    forceMirrorRefresh |= refresh;
                    nextAccessCheck = DateTime.MinValue;
                    shell.Open();
                }
                catch (Exception exception)
                {
                    ShowError(exception);
                }
                finally
                {
                    busy = false;
                }
            }

            private void ConnectMirror(LocalMirror selected)
            {
                string root = selected.Root;
                Guid id = Guid.NewGuid();
                File.WriteAllLines(explorerEntryPath, new[] { id.ToString("D"), root });
                mirror = selected;
                mirrorCancellation = new CancellationTokenSource();
                shell = new ExplorerShell(id);
                try
                {
                    removalRequest = new EventWaitHandle(false, EventResetMode.AutoReset, RemovalRequestName(id));
                    shell.Register(root, Path.Combine(directory, "schooltool.ico"), RemovalExecutable);
                    connectedRoot = root;
                    nextAccessCheck = DateTime.MinValue;
                    nextLegacyRefresh = DateTime.MinValue;
                    SetMirrorStatus(false, "Dateien werden geprüft");
                }
                catch
                {
                    CloseProjection();
                    throw;
                }
            }

            private void CleanPreviousExplorerEntries()
            {
                Guid previous;
                if (File.Exists(explorerEntryPath))
                {
                    string[] registration = File.ReadAllLines(explorerEntryPath);
                    if (registration.Length > 0 && Guid.TryParse(registration[0], out previous))
                    {
                        if (registration.Length == 2)
                            new ExplorerShell(previous).RemoveSavedMirrorRegistration(registration[1],
                                Path.Combine(directory, "schooltool.ico"));
                        else
                            DetachSavedEntry(previous);
                    }
                }
                File.Delete(explorerEntryPath);
                DetachSavedEntry(LegacyExplorerId);
            }

            private void DetachSavedEntry(Guid id)
            {
                string oldRoot = new ExplorerShell(id).RemoveSavedRegistration(
                    Path.Combine(directory, "Ansichten"), Path.Combine(directory, "schooltool.ico"));
                if (oldRoot != null)
                    CloudProjection.DetachSavedFolder(oldRoot);
            }

            private void Refresh()
            {
                Open(refresh: true);
            }

            private async void Disconnect()
            {
                if (busy)
                    return;

                busy = true;
                try
                {
                    if (MessageBox.Show("Schooltool aus der Explorer-Seitenleiste entfernen und diesen Windows-Zugang trennen? Lokal gespeicherte Dateien bleiben verfügbar.",
                        "Schooltool-Verknüpfung entfernen", MessageBoxButtons.YesNo, MessageBoxIcon.Question) != DialogResult.Yes)
                        return;
                    bool deviceDisconnected = await RemoveConnection();
                    if (!exiting)
                    {
                        string status = deviceDisconnected ? DisconnectedText :
                            DisconnectedText + ". Der Server hat die Abmeldung dieses PCs nicht bestätigt.";
                        MessageBox.Show(status, "Schooltool", MessageBoxButtons.OK,
                            deviceDisconnected ? MessageBoxIcon.Information : MessageBoxIcon.Warning);
                    }
                    if (!exiting)
                        ExitThread();
                }
                catch (Exception exception)
                {
                    ShowError(exception);
                }
                finally
                {
                    busy = false;
                }
            }

            private async Task<bool> RemoveConnection()
            {
                string token = api.Token ?? ReadToken();
                string oldRoot = connectedRoot;
                CloseProjection();
                if (mirrorCheck != null)
                    await mirrorCheck;
                api.Token = null;
                File.Delete(tokenPath);
                File.Delete(tokenPath + ".tmp");
                File.WriteAllText(accessProblemPath, "removed");
                reconnectItem.Visible = true;
                tray.Text = "Schooltool – " + DisconnectedText;
                LeaveAccessNotice(oldRoot, "removed");
                try { return token == null || await DisconnectDevice(token); }
                finally { ExplorerApi.DeleteConnectionKey(token); }
            }

            private async Task<bool> DisconnectDevice(string token)
            {
                try
                {
                    await api.Disconnect(token);
                    return true;
                }
                catch (ExplorerRequestException exception)
                {
                    if (exception.IsUnauthorized)
                        return true;
                }
                catch (Exception) { }
                return false;
            }

            private void RejectAccess(ExplorerRequestException failure, bool showHint = true)
            {
                string oldRoot = connectedRoot;
                CloseProjection();
                ExplorerApi.DeleteConnectionKey(api.Token);
                api.Token = null;
                File.Delete(tokenPath);
                string state = failure.WasRevoked ? "revoked" : "invalid";
                File.WriteAllText(accessProblemPath, state);
                reconnectItem.Visible = true;
                if (showHint)
                    ShowReconnectHint(state);
                LeaveAccessNotice(oldRoot, state);
            }

            private void ShowReconnectHint(string state)
            {
                string title = AccessStateTitle(state);
                tray.Text = "Schooltool – " + title;
                tray.ShowBalloonTip(7000, title, "Wähle am Schooltool-Symbol im Infobereich „Erneut verbinden“.", ToolTipIcon.Info);
            }

            private static void LeaveAccessNotice(string oldRoot, string state)
            {
                if (oldRoot == null)
                    return;

                try
                {
                    var directory = new DirectoryInfo(oldRoot);
                    if (!directory.Exists || directory.Attributes.HasFlag(FileAttributes.ReparsePoint))
                        return;
                    string title = AccessStateTitle(state);
                    string notice = Path.Combine(oldRoot, title + ".txt");
                    if (File.Exists(notice) || Directory.Exists(notice))
                        notice = Path.Combine(oldRoot, title + " (" + Guid.NewGuid().ToString("N").Substring(0, 8) + ").txt");
                    using (var file = new FileStream(notice, FileMode.CreateNew, FileAccess.Write, FileShare.Read))
                    using (var writer = new StreamWriter(file, new UTF8Encoding(true)))
                    {
                        writer.WriteLine(title);
                        writer.WriteLine("Diese Explorer-Ansicht ist von Schooltool getrennt. Gespeicherte Dateien sind lokale Kopien.");
                        writer.WriteLine("Wähle in Schooltool unter „Speicher“ den Knopf „Mit Windows-Explorer verbinden“.");
                    }
                }
                catch (IOException) { }
                catch (UnauthorizedAccessException) { }
            }

            private static string AccessStateTitle(string state)
            {
                switch (state)
                {
                    case "revoked": return "Zugriff widerrufen";
                    case "removed": return DisconnectedText;
                    default: return "Zugriff nicht mehr gültig";
                }
            }

            private string ReadToken()
            {
                if (!File.Exists(tokenPath))
                    return null;
                try
                {
                    return Encoding.ASCII.GetString(ProtectedData.Unprotect(File.ReadAllBytes(tokenPath),
                        Encoding.UTF8.GetBytes(BuildSettings.Origin), DataProtectionScope.CurrentUser));
                }
                catch (CryptographicException)
                {
                    return null;
                }
            }

            private void SaveToken(string token)
            {
                byte[] encrypted = ProtectedData.Protect(Encoding.ASCII.GetBytes(token),
                    Encoding.UTF8.GetBytes(BuildSettings.Origin), DataProtectionScope.CurrentUser);
                string temp = tokenPath + ".tmp";
                File.WriteAllBytes(temp, encrypted);
                if (File.Exists(tokenPath))
                    File.Replace(temp, tokenPath, null);
                else
                    File.Move(temp, tokenPath);
            }

            private void CloseProjection()
            {
                if (removalRequest != null)
                    removalRequest.Dispose();
                removalRequest = null;
                if (shell != null)
                    shell.Dispose();
                shell = null;
                if (mirrorCancellation != null)
                {
                    var cancellation = mirrorCancellation;
                    cancellation.Cancel();
                    if (mirrorCheck != null && !mirrorCheck.IsCompleted)
                        mirrorCheck.ContinueWith(_ => cancellation.Dispose(), TaskScheduler.Default);
                    else
                        cancellation.Dispose();
                }
                mirrorCancellation = null;
                forceMirrorRefresh = false;
                Interlocked.Exchange(ref lastFailure, null);
                mirror = null;
                readyStatus = null;
                tray.Icon = logoIcon;
                connectedRoot = null;
                File.Delete(explorerEntryPath);
            }

            protected override void ExitThreadCore()
            {
                exiting = true;
                timer.Dispose();
                CloseProjection();
                tray.Visible = false;
                tray.Dispose();
                readyIcon.Dispose();
                pendingIcon.Dispose();
                logoIcon.Dispose();
                api.Dispose();
                base.ExitThreadCore();
            }
        }

        private sealed class PairDialog : Form
        {
            private readonly CancellationTokenSource cancellation = new CancellationTokenSource();
            private readonly TextBox code;
            private readonly Label status;
            private readonly Button browser;
            private readonly TableLayoutPanel layout;
            private readonly Icon schooltoolIcon;
            private readonly Bitmap schooltoolMark;
            private readonly Font bodyFont;
            private readonly Font headingFont;
            private readonly Font labelFont;
            private readonly Font codeFont;
            internal string Token { get; private set; }

            internal PairDialog(ExplorerApi api) : this()
            {
                browser.Click += (sender, args) => ExplorerShell.Start(BuildSettings.SetupUrl + "?verbinden=1");
                Shown += async (sender, args) => await Pair(api);
            }

            private PairDialog()
            {
                SuspendLayout();
                Font systemFont = SystemFonts.MessageBoxFont;
                bodyFont = new Font(systemFont.FontFamily, Math.Max(12f, systemFont.SizeInPoints * 1.25f), systemFont.Style);
                Font = bodyFont;
                AutoScaleDimensions = new SizeF(96F, 96F);
                Text = "Schooltool verbinden";
                AutoScaleMode = AutoScaleMode.Dpi;
                ClientSize = new Size(648, 352);
                AutoScroll = true;
                FormBorderStyle = FormBorderStyle.FixedDialog;
                MaximizeBox = false;
                MinimizeBox = false;
                StartPosition = FormStartPosition.CenterScreen;
                bool highContrast = SystemInformation.HighContrast;
                Color ink = highContrast ? SystemColors.WindowText : Color.FromArgb(21, 41, 52);
                Color panelColor = highContrast ? SystemColors.Window : Color.FromArgb(236, 245, 246);
                Color petrol = Color.FromArgb(0, 94, 103);
                BackColor = SystemColors.Window;
                ForeColor = ink;

                schooltoolIcon = new Icon(Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "schooltool.ico"));
                schooltoolMark = schooltoolIcon.ToBitmap();
                Icon = schooltoolIcon;
                headingFont = new Font(Font.FontFamily, Font.SizeInPoints * 1.75f, FontStyle.Bold);
                labelFont = new Font(Font, FontStyle.Bold);
                codeFont = new Font("Consolas", Font.SizeInPoints * 3f, FontStyle.Bold);
                var heading = new TableLayoutPanel {
                    AutoSize = true, AutoSizeMode = AutoSizeMode.GrowAndShrink, ColumnCount = 2,
                    Dock = DockStyle.Top, Margin = new Padding(0, 0, 0, 22)
                };
                heading.ColumnStyles.Add(new ColumnStyle(SizeType.AutoSize));
                heading.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100F));
                heading.Controls.Add(new PictureBox {
                    Image = schooltoolMark, SizeMode = PictureBoxSizeMode.Zoom,
                    Size = new Size(48, 48), Margin = new Padding(0, 0, 16, 0), Anchor = AnchorStyles.Left
                }, 0, 0);
                heading.Controls.Add(new Label {
                    Text = "Windows-Explorer verbinden", AutoSize = true, Font = headingFont,
                    Anchor = AnchorStyles.Left, Margin = Padding.Empty
                }, 1, 0);

                var codePanel = new TableLayoutPanel {
                    AutoSize = true, AutoSizeMode = AutoSizeMode.GrowAndShrink, Dock = DockStyle.Top,
                    BackColor = panelColor, ColumnCount = 1, Margin = new Padding(0, 0, 0, 14),
                    Padding = new Padding(22, 16, 22, 16)
                };
                codePanel.Controls.Add(new Label {
                    Text = "Verbindungscode", AutoSize = true, Font = labelFont,
                    Margin = new Padding(0, 0, 0, 8)
                });
                code = new TextBox {
                    ReadOnly = true, AccessibleName = "Verbindungscode", BorderStyle = BorderStyle.None,
                    TextAlign = HorizontalAlignment.Center, Font = codeFont, Dock = DockStyle.Top,
                    BackColor = panelColor, ForeColor = ink, Margin = Padding.Empty
                };
                codePanel.Controls.Add(code);
                status = new Label {
                    Text = "Verbindungscode wird geladen …", AutoSize = true, Dock = DockStyle.Top,
                    ForeColor = highContrast ? SystemColors.WindowText : Color.FromArgb(50, 67, 76),
                    Margin = Padding.Empty
                };

                browser = new Button {
                    Text = "Schooltool im Browser öffnen", AutoSize = true, Enabled = false,
                    MinimumSize = new Size(0, 48), Padding = new Padding(16, 0, 16, 0), Margin = Padding.Empty
                };
                if (!highContrast)
                {
                    browser.FlatStyle = FlatStyle.Flat;
                    browser.FlatAppearance.BorderColor = petrol;
                    browser.BackColor = petrol;
                    browser.ForeColor = Color.White;
                }
                var cancel = new Button {
                    Text = "Abbrechen", AutoSize = true, DialogResult = DialogResult.Cancel,
                    MinimumSize = new Size(0, 48), Padding = new Padding(16, 0, 16, 0), Margin = new Padding(0, 0, 10, 0)
                };
                var actions = new FlowLayoutPanel {
                    AutoSize = true, AutoSizeMode = AutoSizeMode.GrowAndShrink, Dock = DockStyle.Top,
                    FlowDirection = FlowDirection.RightToLeft, Margin = new Padding(0, 22, 0, 0)
                };
                actions.Controls.Add(browser);
                actions.Controls.Add(cancel);
                CancelButton = cancel;
                AcceptButton = browser;

                layout = new TableLayoutPanel {
                    AutoSize = true, AutoSizeMode = AutoSizeMode.GrowAndShrink, Dock = DockStyle.Top,
                    ColumnCount = 1, Padding = new Padding(32, 28, 32, 28)
                };
                layout.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100F));
                layout.Controls.Add(heading);
                layout.Controls.Add(codePanel);
                layout.Controls.Add(status);
                layout.Controls.Add(actions);
                Controls.Add(layout);
                ActiveControl = cancel;
                FormClosing += (sender, args) => cancellation.Cancel();
                ResumeLayout(true);
                layout.SizeChanged += (sender, args) => { if (Visible) FitContentHeight(); };
            }

            protected override void OnLoad(EventArgs args)
            {
                Width = Math.Min(Width, Screen.FromControl(this).WorkingArea.Width);
                FitContentHeight();
                base.OnLoad(args);
            }

            private void FitContentHeight()
            {
                int available = Screen.FromControl(this).WorkingArea.Height - (Height - ClientSize.Height);
                int height = Math.Min(layout.Height, available);
                if (ClientSize.Height != height)
                    ClientSize = new Size(ClientSize.Width, height);
            }

            private async Task Pair(ExplorerApi api)
            {
                string key = null;
                bool keepKey = false;
                try
                {
                    string secret = ExplorerApi.GenerateDeviceSecret();
                    key = ExplorerApi.CreateDeviceKey();
                    var pairing = await api.StartPairing(secret, key, cancellation.Token);
                    if (IsDisposed)
                        return;
                    ShowCode(pairing.code);
                    Token = await api.PollPairing(pairing, secret, key, cancellation.Token);
                    if (!IsDisposed)
                    {
                        keepKey = Token.StartsWith("v2:", StringComparison.Ordinal);
                        DialogResult = DialogResult.OK;
                    }
                }
                catch (OperationCanceledException)
                {
                    if (!IsDisposed && !cancellation.IsCancellationRequested)
                        status.Text = "Schooltool hat nicht geantwortet. Starte die Einrichtung erneut.";
                }
                catch (Exception exception)
                {
                    if (!IsDisposed)
                        status.Text = ErrorMessage(exception);
                }
                finally
                {
                    if (!keepKey)
                        ExplorerApi.DeleteDeviceKey(key);
                }
            }

            private void ShowCode(string pairingCode)
            {
                code.Text = pairingCode;
                code.SelectAll();
                status.Text = "Melde dich im Browser an und bestätige den Code bei „Meine Daten freigeben“.";
                browser.Enabled = true;
            }

            protected override void Dispose(bool disposing)
            {
                base.Dispose(disposing);
                if (disposing)
                {
                    cancellation.Dispose();
                    schooltoolMark.Dispose();
                    schooltoolIcon.Dispose();
                    bodyFont.Dispose();
                    headingFont.Dispose();
                    labelFont.Dispose();
                    codeFont.Dispose();
                }
            }
        }
    }
}
