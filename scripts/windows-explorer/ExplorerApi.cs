using System;
using System.Collections.Generic;
using System.IO;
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

        internal ExplorerRequestException(HttpStatusCode status, bool wasRevoked = false)
            : base(wasRevoked ? "Zugriff widerrufen. Du kannst Schooltool erneut verbinden." : MessageFor(status))
        {
            this.status = status;
            WasRevoked = wasRevoked;
        }
        internal bool WasRevoked { get; private set; }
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
        }

        private sealed class Folder
        {
            public List<ExplorerEntry> entries { get; set; }
            public string next { get; set; }
        }

        private readonly HttpClient http;
        private readonly Action<Exception> report;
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

        internal async Task<Pairing> StartPairing(string secret, CancellationToken cancellation)
        {
            string digest;
            using (var hash = SHA256.Create())
                digest = Hex(hash.ComputeHash(Encoding.ASCII.GetBytes(secret)));
            return await Json<Pairing>("start", new { device_hash = digest }, null, cancellation);
        }

        internal async Task<string> PollPairing(Pairing pairing, string secret, CancellationToken cancellation)
        {
            var expires = DateTime.UtcNow.AddMinutes(10);
            while (DateTime.UtcNow < expires)
            {
                await Task.Delay(TimeSpan.FromSeconds(5), cancellation);
                Claim response = await Json<Claim>("claim", new { pairing.id, device_secret = secret }, null, cancellation);
                if (!String.IsNullOrEmpty(response.token))
                    return response.token;
            }
            throw new IOException("Der Verbindungscode ist abgelaufen. Starte die Einrichtung erneut.");
        }

        internal async Task CheckAccess(string token)
        {
            using (var response = await Send(HttpMethod.Get, "status", null, token, CancellationToken.None).ConfigureAwait(false))
            {
                if (response.StatusCode != HttpStatusCode.NoContent)
                    throw new IOException("Schooltool hat den Verbindungsstatus nicht bestätigt.");
            }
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
            var entries = new List<ExplorerEntry>();
            var cursors = new HashSet<string>();
            string cursor = null;
            do
            {
                Folder page = Json<Folder>("folders", new { path, cursor }, Token, CancellationToken.None).GetAwaiter().GetResult();
                entries.AddRange(page.entries);
                cursor = page.next;
                if (cursor != null && !cursors.Add(cursor))
                    throw new IOException("Schooltool hat eine unvollständige Ordnerliste geliefert.");
            } while (cursor != null);
            return entries;
        }

        public byte[] Read(string path, string version, long offset, int length)
        {
            using (var timeout = new CancellationTokenSource(TimeSpan.FromSeconds(25)))
            using (var response = Post("file", new { path, version, offset, length }, Token, timeout.Token).GetAwaiter().GetResult())
            using (var stream = response.Content.ReadAsStreamAsync().GetAwaiter().GetResult())
            {
                if (response.Content.Headers.ContentLength != length)
                    throw new IOException("Schooltool hat einen unvollständigen Dateiteil geliefert.");

                var bytes = new byte[length];
                int position = 0;
                while (position < bytes.Length)
                {
                    int read = stream.ReadAsync(bytes, position, bytes.Length - position, timeout.Token).GetAwaiter().GetResult();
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
                if (payload != null)
                    request.Content = new StringContent(new JavaScriptSerializer().Serialize(payload), Encoding.UTF8, "application/json");
                request.Headers.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
                if (token != null)
                    request.Headers.Authorization = new AuthenticationHeaderValue("Bearer", token);

                HttpCompletionOption mode = endpoint == "file" ? HttpCompletionOption.ResponseHeadersRead : HttpCompletionOption.ResponseContentRead;
                HttpResponseMessage response = await http.SendAsync(request, mode, cancellation).ConfigureAwait(false);
                if (response.IsSuccessStatusCode)
                    return response;

                IEnumerable<string> access;
                bool wasRevoked = response.Headers.TryGetValues("X-Schooltool-Access", out access) &&
                    new HashSet<string>(access, StringComparer.Ordinal).Contains("revoked");
                var error = new ExplorerRequestException(response.StatusCode, wasRevoked);
                response.Dispose();
                throw error;
            }
        }

        private static string Hex(byte[] bytes)
        {
            return BitConverter.ToString(bytes).Replace("-", "").ToLowerInvariant();
        }

        public void Dispose() { http.Dispose(); }
    }
}
