using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Net;
using System.Net.Http;
using System.Net.Http.Headers;
using System.Security.Cryptography;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;

namespace Schooltool.Explorer
{
    internal interface IExplorerSource
    {
        List<ExplorerEntry> List(string path);
        byte[] Read(string path, string version, long offset, int length);
        void Report(Exception exception);
    }

    internal sealed class ExplorerEntry
    {
        public string name { get; set; }
        public bool directory { get; set; }
        public long bytes { get; set; }
        public string version { get; set; }
    }

    internal sealed class ExplorerRequestException : IOException
    {
        private readonly HttpStatusCode status;

        internal ExplorerRequestException(HttpStatusCode status, bool wasRevoked = false, TimeSpan? retryAfter = null)
            : base(wasRevoked ? "Zugriff widerrufen. Du kannst Schooltool erneut verbinden." : MessageFor(status))
        {
            this.status = status;
            WasRevoked = wasRevoked;
            RetryAfter = retryAfter;
        }
        internal bool WasRevoked { get; private set; }
        internal TimeSpan? RetryAfter { get; private set; }
        internal bool IsUnauthorized { get { return status == HttpStatusCode.Unauthorized || status == HttpStatusCode.Forbidden; } }
        internal bool RequiresRefresh { get { return status == HttpStatusCode.Conflict || status == HttpStatusCode.NotFound; } }

        private static string MessageFor(HttpStatusCode code)
        {
            switch (code)
            {
                case HttpStatusCode.Unauthorized:
                case HttpStatusCode.Forbidden:
                    return "Der Zugriff auf Meine Daten ist abgelaufen oder wurde widerrufen. Öffne Schooltool erneut.";
                case HttpStatusCode.NotFound:
                case HttpStatusCode.Conflict:
                    return "Die Datei wurde verschoben oder geändert. Aktualisiere Schooltool.";
                case (HttpStatusCode)429:
                    return "Schooltool erhält gerade zu viele Anfragen. Versuche es in Kürze erneut.";
                default:
                    return "Schooltool oder der persönliche Speicher ist gerade nicht erreichbar.";
            }
        }
    }

    internal sealed class ExplorerApi : IExplorerSource, IDisposable
    {
        internal sealed class Pairing
        {
            public string id { get; set; }
            public string code { get; set; }
        }

        private sealed class Claim
        {
            public string token { get; set; }
            public string device_id { get; set; }
            public int expires_in { get; set; }
        }

        private sealed class DeviceChallenge
        {
            public string challenge { get; set; }
        }

        private sealed class Folder
        {
            public List<ExplorerEntry> entries { get; set; }
            public string next { get; set; }
            public StorageOperation operation_status { get; set; }
        }

        internal sealed class StorageOperation
        {
            public bool busy { get; set; }
            public string phase { get; set; }
            public string revision { get; set; }
            public string action { get; set; }
            public string source { get; set; }
            public string target { get; set; }
        }

        internal sealed class StorageStatus
        {
            public string Identity { get; set; }
            public string Revision { get; set; }
        }

        private readonly HttpClient http;
        private readonly Action<Exception> report;
        private readonly SemaphoreSlim renewal = new SemaphoreSlim(1, 1);
        private string currentDevice;
        private string currentBearer;
        private DateTime bearerExpires;
        internal string Token { get; set; }

        internal ExplorerApi(Action<Exception> report)
        {
            this.report = report;
            // Redirects are rejected so bearer credentials stay with the configured Schooltool server.
            http = new HttpClient(new HttpClientHandler { AllowAutoRedirect = false, UseCookies = false });
            http.BaseAddress = new Uri(BuildSettings.Origin + "/api/windows-explorer/v1/");
            http.Timeout = TimeSpan.FromSeconds(25);
        }

        internal static string GenerateDeviceSecret()
        {
            var bytes = new byte[32];
            using (var rng = RandomNumberGenerator.Create())
                rng.GetBytes(bytes);
            return Hex(bytes);
        }

        private static readonly CngProvider DeviceProvider = CngProvider.MicrosoftSoftwareKeyStorageProvider;
        private const string DeviceKeyPrefix = "Schooltool.Explorer.";

        internal static string CreateDeviceKey()
        {
            string name = DeviceKeyPrefix + Guid.NewGuid().ToString("N");
            var options = new CngKeyCreationParameters {
                Provider = DeviceProvider, ExportPolicy = CngExportPolicies.None,
                KeyUsage = CngKeyUsages.Signing
            };
            options.Parameters.Add(new CngProperty("Length", BitConverter.GetBytes(2048), CngPropertyOptions.None));
            using (CngKey.Create(CngAlgorithm.Rsa, name, options)) { }
            return name;
        }

        internal static void DeleteDeviceKey(string name)
        {
            if (String.IsNullOrEmpty(name) || !name.StartsWith(DeviceKeyPrefix, StringComparison.Ordinal))
                return;
            try
            {
                using (CngKey key = CngKey.Open(name, DeviceProvider))
                    key.Delete();
            }
            catch (CryptographicException) { }
        }

        internal static void DeleteConnectionKey(string connection)
        {
            try
            {
                string[] parts = DeviceParts(connection);
                if (parts != null)
                    DeleteDeviceKey(parts[2]);
            }
            catch (ExplorerRequestException) { }
        }

        internal async Task<Pairing> StartPairing(string secret, string keyName, CancellationToken cancellation)
        {
            string digest;
            using (var hash = SHA256.Create())
                digest = Hex(hash.ComputeHash(Encoding.ASCII.GetBytes(secret)));
            string deviceKey;
            using (CngKey key = CngKey.Open(keyName, DeviceProvider))
            using (var signer = new RSACng(key))
                deviceKey = Convert.ToBase64String(signer.ExportParameters(false).Modulus);
            return await Json<Pairing>("start", new { device_hash = digest, device_key = deviceKey, device_name = Environment.MachineName }, null, cancellation);
        }

        internal async Task<string> PollPairing(Pairing pairing, string secret, string keyName, CancellationToken cancellation)
        {
            var expires = DateTime.UtcNow.AddMinutes(10);
            while (DateTime.UtcNow < expires)
            {
                await Task.Delay(TimeSpan.FromSeconds(5), cancellation);
                Claim response = await Json<Claim>("claim", new { pairing.id, device_secret = secret }, null, cancellation);
                if (!String.IsNullOrEmpty(response.token))
                {
                    if (response.device_id == null)
                        return response.token;
                    if (response.device_id != pairing.id)
                        throw new IOException("Schooltool hat eine ungültige Geräteverbindung geliefert.");
                    string connection = "v2:" + response.device_id + ":" + keyName;
                    await renewal.WaitAsync(cancellation).ConfigureAwait(false);
                    try { RememberBearer(connection, response); }
                    finally { renewal.Release(); }
                    return connection;
                }
            }
            throw new IOException("Der Verbindungscode ist abgelaufen. Starte die Einrichtung erneut.");
        }

        internal async Task<string> CheckAccess(string token)
        {
            return (await Status(token, CancellationToken.None).ConfigureAwait(false)).Identity;
        }

        internal async Task<StorageStatus> Status(string token, CancellationToken cancellation)
        {
            using (var response = await Send(HttpMethod.Get, "status", null, token, cancellation).ConfigureAwait(false))
            {
                if (response.StatusCode != HttpStatusCode.NoContent)
                    throw new IOException("Schooltool hat den Verbindungsstatus nicht bestätigt.");
                string identity = "device:" + token;
                string storageId = Header(response, "X-Schooltool-Storage-Id");
                if (storageId != null)
                {
                    if (!System.Text.RegularExpressions.Regex.IsMatch(storageId, "\\A[0-9a-f]{64}\\z"))
                        throw new IOException("Schooltool hat eine ungültige Speicherzuordnung geliefert.");
                    identity = "storage:" + storageId;
                }
                string revision = Header(response, "X-Schooltool-Storage-Revision");
                Guid parsed;
                if (revision != null && revision != "initial" && revision != "busy" && !Guid.TryParseExact(revision, "D", out parsed))
                    throw new IOException("Schooltool hat einen ungültigen Bestandsstand geliefert.");
                return new StorageStatus { Identity = identity, Revision = revision };
            }
        }

        private static string Header(HttpResponseMessage response, string name)
        {
            IEnumerable<string> values;
            return response.Headers.TryGetValues(name, out values) ? values.Single() : null;
        }

        private static string[] DeviceParts(string connection)
        {
            if (connection == null || !connection.StartsWith("v2:", StringComparison.Ordinal))
                return null;
            string[] parts = connection.Split(':');
            Guid parsed;
            if (parts.Length != 3 || !Guid.TryParseExact(parts[1], "D", out parsed)
                || !parts[2].StartsWith(DeviceKeyPrefix, StringComparison.Ordinal)
                || !Guid.TryParseExact(parts[2].Substring(DeviceKeyPrefix.Length), "N", out parsed))
                throw new ExplorerRequestException(HttpStatusCode.Unauthorized);
            return parts;
        }

        private void RememberBearer(string connection, Claim response)
        {
            if (response.expires_in < 1 || response.expires_in > 600 ||
                !System.Text.RegularExpressions.Regex.IsMatch(response.token ?? "", "\\A[a-f0-9]{64}\\z"))
                throw new IOException("Schooltool hat eine ungültige Gerätefreigabe geliefert.");
            currentDevice = connection;
            currentBearer = response.token;
            bearerExpires = DateTime.UtcNow.AddSeconds(response.expires_in);
        }

        private async Task<string> Bearer(string connection, CancellationToken cancellation)
        {
            string[] parts = DeviceParts(connection);
            if (parts == null)
                return connection;
            await renewal.WaitAsync(cancellation).ConfigureAwait(false);
            try
            {
                if (currentDevice == connection && DateTime.UtcNow.AddSeconds(35) < bearerExpires)
                    return currentBearer;
                string id = parts[1];
                DeviceChallenge proof = await Json<DeviceChallenge>("device-challenge", new { id }, null, cancellation).ConfigureAwait(false);
                if (String.IsNullOrEmpty(proof.challenge) || proof.challenge.Length > 2048)
                    throw new IOException("Schooltool hat eine ungültige Geräteabfrage geliefert.");
                string signature;
                try
                {
                    using (CngKey key = CngKey.Open(parts[2], DeviceProvider))
                    using (var signer = new RSACng(key))
                        signature = Convert.ToBase64String(signer.SignData(Encoding.ASCII.GetBytes(
                            "schooltool-explorer-refresh-v1:" + id + ":" + proof.challenge), HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1));
                }
                catch (CryptographicException)
                {
                    throw new ExplorerRequestException(HttpStatusCode.Unauthorized);
                }
                Claim grant = await Json<Claim>("renew", new { id, proof.challenge, signature }, null, cancellation).ConfigureAwait(false);
                RememberBearer(connection, grant);
                return currentBearer;
            }
            finally { renewal.Release(); }
        }

        internal async Task Disconnect(string token)
        {
            using (var response = await Send(HttpMethod.Post, "disconnect", new { }, token, CancellationToken.None).ConfigureAwait(false))
            {
                if (response.StatusCode != HttpStatusCode.NoContent)
                    throw new IOException("Schooltool hat das Trennen dieses Geräts nicht bestätigt.");
            }
        }

        public List<ExplorerEntry> List(string path)
        {
            return List(path, Token, null, CancellationToken.None);
        }

        internal List<ExplorerEntry> List(string path, string token, Action<StorageOperation> check, CancellationToken cancellation, bool recursive = false)
        {
            var entries = new List<ExplorerEntry>();
            var cursors = new HashSet<string>();
            string cursor = null;
            do
            {
                cancellation.ThrowIfCancellationRequested();
                Folder page = WithRateLimitRetry(() => Json<Folder>("folders", new { path, cursor, recursive }, token, cancellation)
                    .GetAwaiter().GetResult(), cancellation);
                if (page == null || page.entries == null)
                    throw new IOException("Schooltool hat eine unvollständige Ordnerliste geliefert.");
                if (check != null)
                    check(page.operation_status);
                entries.AddRange(page.entries);
                cursor = page.next;
                if (cursor != null && !cursors.Add(cursor))
                    throw new IOException("Schooltool hat eine unvollständige Ordnerliste geliefert.");
            } while (cursor != null);
            return entries;
        }

        public byte[] Read(string path, string version, long offset, int length)
        {
            return Read(path, version, offset, length, Token, CancellationToken.None);
        }

        internal byte[] Read(string path, string version, long offset, int length, string token, CancellationToken cancellation)
        {
            return WithRateLimitRetry(() => {
                using (var timeout = CancellationTokenSource.CreateLinkedTokenSource(cancellation))
                {
                    timeout.CancelAfter(TimeSpan.FromSeconds(25));
                    return ReadRange(path, version, offset, length, token, timeout.Token);
                }
            }, cancellation);
        }

        private static T WithRateLimitRetry<T>(Func<T> request, CancellationToken cancellation)
        {
            try { return request(); }
            catch (ExplorerRequestException failure)
            {
                if (!failure.RetryAfter.HasValue || !cancellation.CanBeCanceled)
                    throw;
                if (cancellation.WaitHandle.WaitOne(failure.RetryAfter.Value))
                    cancellation.ThrowIfCancellationRequested();
                return request();
            }
        }

        private byte[] ReadRange(string path, string version, long offset, int length, string token, CancellationToken cancellation)
        {
            using (var response = Post("file", new { path, version, offset, length }, token, cancellation).GetAwaiter().GetResult())
            using (var stream = response.Content.ReadAsStreamAsync().GetAwaiter().GetResult())
            {
                if (response.Content.Headers.ContentLength != length)
                    throw new IOException("Schooltool hat einen unvollständigen Dateiteil geliefert.");

                var bytes = new byte[length];
                int position = 0;
                while (position < bytes.Length)
                {
                    int read = stream.ReadAsync(bytes, position, bytes.Length - position, cancellation).GetAwaiter().GetResult();
                    if (read == 0)
                        throw new IOException("Die Verbindung wurde während des Lesens unterbrochen.");
                    position += read;
                }

                return bytes;
            }
        }

        public void Report(Exception exception)
        {
            if (report != null)
                report(exception);
        }

        private async Task<T> Json<T>(string endpoint, object payload, string token, CancellationToken cancellation)
        {
            using (var response = await Post(endpoint, payload, token, cancellation).ConfigureAwait(false))
            {
                string json = await response.Content.ReadAsStringAsync().ConfigureAwait(false);
                return new JavaScriptSerializer().Deserialize<T>(json);
            }
        }

        private async Task<HttpResponseMessage> Post(string endpoint, object payload, string token, CancellationToken cancellation)
        {
            return await Send(HttpMethod.Post, endpoint, payload, token, cancellation).ConfigureAwait(false);
        }

        private async Task<HttpResponseMessage> Send(HttpMethod method, string endpoint, object payload, string token, CancellationToken cancellation)
        {
            using (var request = new HttpRequestMessage(method, endpoint))
            {
                string body = payload == null ? "" : new JavaScriptSerializer().Serialize(payload);
                if (payload != null)
                    request.Content = new StringContent(body, Encoding.UTF8, "application/json");
                request.Headers.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
                if (token != null)
                {
                    string[] device = DeviceParts(token);
                    if (device == null)
                        throw new ExplorerRequestException(HttpStatusCode.Unauthorized);
                    string bearer = await Bearer(token, cancellation).ConfigureAwait(false);
                    request.Headers.Authorization = new AuthenticationHeaderValue("Bearer", bearer);
                    SignRequest(request, endpoint, body, bearer, device[2]);
                }

                HttpCompletionOption mode = endpoint == "file" ? HttpCompletionOption.ResponseHeadersRead : HttpCompletionOption.ResponseContentRead;
                HttpResponseMessage response = await http.SendAsync(request, mode, cancellation).ConfigureAwait(false);
                if (response.IsSuccessStatusCode)
                    return response;

                IEnumerable<string> access;
                bool wasRevoked = response.Headers.TryGetValues("X-Schooltool-Access", out access) &&
                    new HashSet<string>(access, StringComparer.Ordinal).Contains("revoked");
                var retry = response.Headers.RetryAfter;
                double delay = retry != null && retry.Delta.HasValue ? retry.Delta.Value.TotalSeconds : 60;
                TimeSpan? retryAfter = response.StatusCode == (HttpStatusCode)429
                    ? TimeSpan.FromSeconds(Math.Max(1, Math.Min(65, delay))) : (TimeSpan?)null;
                var error = new ExplorerRequestException(response.StatusCode, wasRevoked, retryAfter);
                response.Dispose();
                throw error;
            }
        }

        private static void SignRequest(HttpRequestMessage request, string endpoint, string body, string bearer, string keyName)
        {
            string timestamp = DateTimeOffset.UtcNow.ToUnixTimeSeconds().ToString(System.Globalization.CultureInfo.InvariantCulture);
            string nonce = Guid.NewGuid().ToString("N");
            string message;
            using (var hash = SHA256.Create())
            {
                message = String.Join("\n", new[] {
                    "schooltool-explorer-request-v1", request.Method.Method, "windows-explorer." + endpoint,
                    Hex(hash.ComputeHash(Encoding.ASCII.GetBytes(bearer))),
                    Hex(hash.ComputeHash(Encoding.UTF8.GetBytes(body))), timestamp, nonce
                });
            }

            try
            {
                using (CngKey key = CngKey.Open(keyName, DeviceProvider))
                using (var signer = new RSACng(key))
                {
                    byte[] signature = signer.SignData(Encoding.UTF8.GetBytes(message), HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1);
                    request.Headers.Add("X-Schooltool-Device-Time", timestamp);
                    request.Headers.Add("X-Schooltool-Device-Nonce", nonce);
                    request.Headers.Add("X-Schooltool-Device-Signature", Convert.ToBase64String(signature));
                }
            }
            catch (CryptographicException)
            {
                throw new ExplorerRequestException(HttpStatusCode.Unauthorized);
            }
        }

        private static string Hex(byte[] bytes)
        {
            return BitConverter.ToString(bytes).Replace("-", "").ToLowerInvariant();
        }

        public void Dispose() { http.Dispose(); }
    }
}
