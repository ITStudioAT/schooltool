<?php

namespace App\ABA\Services;

use App\Support\RemoteUrlGuard;
use Illuminate\Support\Facades\Http;

/**
 * Ruft den Inhalt einer registrierten ABA-Quelle per HTTP ab.
 *
 * Nur explizit aktivierte Quellen mit gültiger URL werden tatsächlich abgerufen.
 * Verbindungsfehler werden sauber abgefangen – keine Exception bis ins UI.
 *
 * @return array{
 *   source_id: string,
 *   url: string|null,
 *   fetched_at: string,
 *   http_status: int|null,
 *   reachable: bool|null,
 *   content: string|null,
 *   content_length: int|null,
 *   fetch_duration_ms: int,
 *   skipped: bool,
 *   error: string|null
 * }
 */
class FetchSourceContent
{
    private const TIMEOUT_SECONDS = 12;

    private const MAX_RESPONSE_BYTES = 5 * 1024 * 1024;

    private const USER_AGENT = 'AHS-ABA-FreshnessCheck/1.0 (Schulwerkzeug; Bildungsministerium AT)';

    public function fetch(array $source): array
    {
        $url = $source['url'] ?? null;
        $enabled = $source['enabled'] ?? false;
        $strategy = $source['fetch_strategy'] ?? 'disabled';

        if (empty($url) || ! $enabled || $strategy === 'disabled') {
            return $this->skipped($source['source_id'], $url, 'Quelle ohne URL oder deaktiviert.');
        }

        $startMs = (int) round(microtime(true) * 1000);

        try {
            $target = app(RemoteUrlGuard::class)->resolve($url);
            if (! defined('CURLOPT_RESOLVE') || ! function_exists('curl_exec')) {
                return $this->skipped($source['source_id'], $url, 'Der abgesicherte Abruf ist nicht verfügbar.');
            }
            $ip = str_contains($target['ip'], ':') ? '['.$target['ip'].']' : $target['ip'];
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(4)
                ->withOptions([
                    'allow_redirects' => false,
                    'proxy' => '',
                    'stream' => false,
                    'decode_content' => false,
                    'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$ip}"]],
                    'progress' => static function ($total, $downloaded): void {
                        if ($total > self::MAX_RESPONSE_BYTES || $downloaded > self::MAX_RESPONSE_BYTES) {
                            throw new \RuntimeException('Die Antwort der Quelle ist zu groß.');
                        }
                    },
                ])
                ->withHeaders(['User-Agent' => self::USER_AGENT, 'Accept-Encoding' => 'identity'])
                ->get($target['url']);

            $encoding = strtolower(trim($response->header('Content-Encoding') ?? ''));
            if ($encoding !== '' && $encoding !== 'identity') {
                return $this->skipped($source['source_id'], $url, 'Die Quelle hat ein nicht unterstütztes Antwortformat gesendet.');
            }

            $durationMs = (int) round(microtime(true) * 1000) - $startMs;
            $successful = $response->successful();
            $body = $successful ? $response->body() : null;
            if (is_string($body) && strlen($body) > self::MAX_RESPONSE_BYTES) {
                return $this->skipped($source['source_id'], $url, 'Die Antwort der Quelle ist zu groß.');
            }

            return [
                'source_id' => $source['source_id'],
                'url' => $url,
                'fetched_at' => now()->toIso8601String(),
                'http_status' => $response->status(),
                'reachable' => $successful,
                'content' => $body,
                'content_length' => $body !== null ? strlen($body) : null,
                'fetch_duration_ms' => $durationMs,
                'skipped' => false,
                'error' => $successful ? null : "HTTP {$response->status()}",
            ];
        } catch (\Throwable) {
            $durationMs = (int) round(microtime(true) * 1000) - $startMs;

            return [
                'source_id' => $source['source_id'],
                'url' => $url,
                'fetched_at' => now()->toIso8601String(),
                'http_status' => null,
                'reachable' => false,
                'content' => null,
                'content_length' => null,
                'fetch_duration_ms' => $durationMs,
                'skipped' => false,
                'error' => 'Verbindungsfehler beim Abruf der Quelle.',
            ];
        }
    }

    private function skipped(string $sourceId, ?string $url, string $reason): array
    {
        return [
            'source_id' => $sourceId,
            'url' => $url,
            'fetched_at' => now()->toIso8601String(),
            'http_status' => null,
            'reachable' => null,
            'content' => null,
            'content_length' => null,
            'fetch_duration_ms' => 0,
            'skipped' => true,
            'error' => $reason,
        ];
    }
}
