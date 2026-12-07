<?php

namespace App\Services\MaterialsV2;

use App\Support\RemoteUrlGuard;
use DOMDocument;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

class MaterialV2LinkPreviewService
{
    private const MaxHtmlBytes = 524288;

    private const MaxRedirects = 3;

    public function __construct(
        private readonly RemoteUrlGuard $remoteUrlGuard,
    ) {}

    /**
     * @return array{
     *     reachable: bool,
     *     status: string,
     *     url: string,
     *     title: ?string,
     *     message: string,
     *     http_status: ?int
     * }
     */
    public function inspect(string $url): array
    {
        $currentUrl = $url;

        for ($redirectCount = 0; $redirectCount <= self::MaxRedirects; $redirectCount++) {
            try {
                $remoteUrl = $this->remoteUrlGuard->resolve($currentUrl);
            } catch (InvalidArgumentException) {
                $message = $redirectCount === 0
                    ? 'Die Zieladresse kann aus Sicherheitsgründen nicht geprüft werden.'
                    : 'Die Weiterleitung auf eine nicht erlaubte Zieladresse wurde blockiert.';

                return $this->warning($currentUrl, $message);
            }

            if (! defined('CURLOPT_RESOLVE') || ! function_exists('curl_exec')) {
                return $this->warning(
                    $remoteUrl['url'],
                    'Die sichere Zielprüfung ist auf diesem Server nicht verfügbar.',
                );
            }

            try {
                $response = $this->request($remoteUrl);
            } catch (Throwable) {
                return $this->warning(
                    $remoteUrl['url'],
                    'Die Zieladresse konnte vom Server derzeit nicht geprüft werden. Du kannst den Link im Browser öffnen und prüfen.',
                );
            }

            if ($response->redirect()) {
                $location = trim($response->header('Location'));

                if ($location === '') {
                    return $this->warning(
                        $remoteUrl['url'],
                        'Die Zieladresse antwortet mit einer ungültigen Weiterleitung.',
                        $response->status(),
                    );
                }

                if ($redirectCount === self::MaxRedirects) {
                    return $this->warning(
                        $remoteUrl['url'],
                        'Die Zieladresse leitet zu oft weiter.',
                        $response->status(),
                    );
                }

                try {
                    $currentUrl = $this->resolveRedirectUrl($remoteUrl['url'], $location);
                } catch (Throwable) {
                    return $this->warning(
                        $remoteUrl['url'],
                        'Die Zieladresse antwortet mit einer ungültigen Weiterleitung.',
                        $response->status(),
                    );
                }

                continue;
            }

            if (! $response->successful()) {
                return $this->warning(
                    $remoteUrl['url'],
                    "Die Zieladresse antwortet mit HTTP-Status {$response->status()}.",
                    $response->status(),
                );
            }

            $contentType = Str::lower($response->header('Content-Type'));
            if ($contentType !== '' && ! Str::contains($contentType, ['text/html', 'application/xhtml+xml'])) {
                return $this->warning(
                    $remoteUrl['url'],
                    'Die Zieladresse ist erreichbar, liefert aber keine Webseite.',
                    $response->status(),
                    true,
                );
            }

            $preview = $this->readPreview($response);
            $truncated = strlen($preview) > self::MaxHtmlBytes;
            $html = substr($preview, 0, self::MaxHtmlBytes);
            // A parser can treat an unfinished title at the cut-off as complete.
            $title = $truncated && ! preg_match('/<\/title\s*>/i', $html) ? null : $this->extractTitle($html);
            $title ??= $this->fetchYouTubeTitle($remoteUrl['url']);
            if ($title === null) {
                return $this->warning(
                    $remoteUrl['url'],
                    $truncated
                        ? 'Die Zieladresse ist erreichbar. Im geprüften Seitenanfang wurde kein vollständiger Titel gefunden.'
                        : 'Die Zieladresse ist erreichbar, enthält aber keinen Seitentitel.',
                    $response->status(),
                    true,
                );
            }

            return [
                'reachable' => true,
                'status' => 'success',
                'url' => $remoteUrl['url'],
                'title' => $title,
                'message' => 'Zieladresse erreichbar. Der Seitentitel wurde gefunden.',
                'http_status' => $response->status(),
            ];
        }

        return $this->warning($currentUrl, 'Die Zieladresse konnte nicht geprüft werden.');
    }

    /**
     * @param  array{url:string,host:string,port:int,ip:string}  $remoteUrl
     */
    private function request(array $remoteUrl, bool $html = true): Response
    {
        $resolvedIp = str_contains($remoteUrl['ip'], ':')
            ? "[{$remoteUrl['ip']}]"
            : $remoteUrl['ip'];

        $body = Utils::streamFor('');
        $responseHeaders = null;
        $previewComplete = false;
        $preview = '';
        $sink = FnStream::decorate($body, [
            'write' => function (string $chunk) use ($body, $html, &$preview, &$previewComplete): int {
                $previewChunk = substr($chunk, 0, self::MaxHtmlBytes + 1 - strlen($preview));
                $preview .= $previewChunk;
                $body->write($previewChunk);

                if (strlen($preview) > self::MaxHtmlBytes || ($html && stripos($preview, '</head>') !== false)) {
                    $previewComplete = true;

                    // Abort the transfer after the bounded preview; recover only this intentional stop below.
                    return 0;
                }

                return strlen($chunk);
            },
        ]);

        try {
            return Http::connectTimeout(3)
                ->timeout(8)
                ->setHandler(fn (RequestInterface $request, array $options): PromiseInterface => (new CurlHandler)(
                    $request,
                    ['sink' => $sink] + $options,
                ))
                ->withHeaders([
                    'Accept' => $html ? 'text/html,application/xhtml+xml;q=0.9' : 'application/json',
                    'User-Agent' => 'Schooltool-Link-Pruefung/1.0',
                ])
                ->withOptions([
                    'allow_redirects' => false,
                    'proxy' => '',
                    'on_headers' => function (ResponseInterface $response) use (&$responseHeaders): void {
                        $responseHeaders = $response;
                    },
                    'curl' => [
                        constant('CURLOPT_RESOLVE') => [
                            "{$remoteUrl['host']}:{$remoteUrl['port']}:{$resolvedIp}",
                        ],
                    ],
                ])
                ->get($remoteUrl['url']);
        } catch (Throwable $exception) {
            if (! $previewComplete || $responseHeaders === null) {
                throw $exception;
            }

            return new Response($responseHeaders->withBody(Utils::streamFor($preview)));
        }
    }

    private function fetchYouTubeTitle(string $url): ?string
    {
        $uri = new Uri($url);
        if (! in_array($uri->getHost(), ['youtube.com', 'www.youtube.com', 'm.youtube.com'], true)) {
            return null;
        }

        if ($uri->getPath() === '/watch') {
            parse_str($uri->getQuery(), $query);
            $videoId = $query['v'] ?? null;
        } else {
            preg_match('~^/(?:shorts|live|embed)/([^/]+)/?$~D', $uri->getPath(), $matches);
            $videoId = $matches[1] ?? null;
        }

        if (! is_string($videoId) || ! preg_match('/^[A-Za-z0-9_-]{11}$/D', $videoId)) {
            return null;
        }

        $metadataUrl = 'https://www.youtube.com/oembed?'.http_build_query([
            'url' => "https://www.youtube.com/watch?v={$videoId}",
            'format' => 'json',
        ]);

        try {
            $response = $this->request($this->remoteUrlGuard->resolve($metadataUrl), html: false);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $preview = $this->readPreview($response);
        if (strlen($preview) > self::MaxHtmlBytes) {
            return null;
        }

        $title = json_decode($preview, true)['title'] ?? null;
        $title = is_string($title) ? Str::squish($title) : '';

        return $title === '' ? null : Str::limit($title, 255, '');
    }

    private function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        return (string) UriResolver::resolve(
            new Uri($baseUrl),
            new Uri($location),
        )->withFragment('');
    }

    private function readPreview(Response $response): string
    {
        $body = $response->toPsrResponse()->getBody();
        $html = '';

        // The extra byte signals that the response did not fit in the preview.
        while (! $body->eof() && strlen($html) <= self::MaxHtmlBytes) {
            $chunk = $body->read(min(8192, self::MaxHtmlBytes + 1 - strlen($html)));
            if ($chunk === '') {
                break;
            }

            $html .= $chunk;

            if (stripos($html, '</head>') !== false) {
                break;
            }
        }

        return $html;
    }

    private function extractTitle(string $html): ?string
    {
        if (trim($html) === '') {
            return null;
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $previousUseInternalErrors = libxml_use_internal_errors(true);

        try {
            $loaded = $document->loadHTML(
                '<?xml encoding="UTF-8">'.$html,
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousUseInternalErrors);
        }

        if (! $loaded) {
            return null;
        }

        $title = Str::squish((string) $document->getElementsByTagName('title')->item(0)?->textContent);

        return $title === '' ? null : Str::limit($title, 255, '');
    }

    /**
     * @return array{
     *     reachable: bool,
     *     status: string,
     *     url: string,
     *     title: null,
     *     message: string,
     *     http_status: ?int
     * }
     */
    private function warning(
        string $url,
        string $message,
        ?int $httpStatus = null,
        bool $reachable = false,
    ): array {
        return [
            'reachable' => $reachable,
            'status' => 'warning',
            'url' => $url,
            'title' => null,
            'message' => $message,
            'http_status' => $httpStatus,
        ];
    }
}
