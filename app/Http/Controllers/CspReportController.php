<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use JsonException;

class CspReportController
{
    public const string PATH = 'api/security/csp-report';

    private const int MAX_BYTES = 16_384;

    private const int MAX_REPORTS = 10;

    private const array DIRECTIVES = [
        'script-src', 'script-src-elem', 'script-src-attr', 'object-src', 'base-uri', 'frame-ancestors', 'form-action',
    ];

    public function __invoke(Request $request): Response
    {
        $type = strtolower(trim(explode(';', (string) $request->header('Content-Type'), 2)[0]));
        abort_unless(in_array($type, ['application/csp-report', 'application/reports+json'], true), 415);

        $payload = stream_get_contents($request->getContent(true), self::MAX_BYTES + 1);
        abort_unless(is_string($payload) && strlen($payload) <= self::MAX_BYTES, 413);

        try {
            $document = json_decode($payload, true, 12, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return response()->noContent();
        }

        if ($type === 'application/csp-report' && is_array($document['csp-report'] ?? null)) {
            $this->record($document['csp-report']);
        } elseif ($type === 'application/reports+json' && is_array($document) && array_is_list($document)) {
            foreach (array_slice($document, 0, self::MAX_REPORTS) as $report) {
                if (is_array($report) && ($report['type'] ?? null) === 'csp-violation' && is_array($report['body'] ?? null)) {
                    $this->record($report['body'], $report['url'] ?? null);
                }
            }
        }

        return response()->noContent();
    }

    private function record(array $body, mixed $fallbackUrl = null): void
    {
        $directive = $body['effectiveDirective'] ?? $body['effective-directive'] ?? $body['violated-directive'] ?? null;
        $disposition = $body['disposition'] ?? null;
        if (! in_array($directive, self::DIRECTIVES, true) || ! in_array($disposition, ['enforce', 'report'], true)) {
            return;
        }

        $document = $body['documentURL'] ?? $body['document-uri'] ?? $fallbackUrl;
        $blocked = $body['blockedURL'] ?? $body['blocked-uri'] ?? null;
        $details = [
            'surface' => $this->surface($document),
            'directive' => $directive,
            'blocked_type' => $this->blockedType($blocked),
            'disposition' => $disposition,
        ];

        if (Cache::add('csp-violation:'.implode(':', $details), true, now()->addMinutes(5))) {
            Log::channel('csp')->notice('Browser security policy violation.', $details);
        }
    }

    private function surface(mixed $document): string
    {
        $path = is_string($document) ? parse_url($document, PHP_URL_PATH) : null;
        if (! is_string($path) || $path === '') {
            return 'unknown';
        }
        if ($path === '/') {
            return 'home';
        }

        $firstSegment = explode('/', ltrim($path, '/'), 2)[0];

        return in_array($firstSegment, [
            'admin', 'homepage', 'student', 'students-timetables', 'application', 'documentation',
            'learning-materials', 'explanations', 'multiple-choice', 'teaching', '00-manager',
        ], true) ? $firstSegment : 'other';
    }

    private function blockedType(mixed $blocked): string
    {
        if (! is_string($blocked)) {
            return 'unknown';
        }
        if (in_array($blocked, ['inline', 'eval', 'wasm-eval'], true)) {
            return $blocked;
        }

        return match (parse_url($blocked, PHP_URL_SCHEME)) {
            'http', 'https' => 'network',
            'data', 'blob' => 'local-data',
            'chrome-extension', 'moz-extension', 'safari-web-extension' => 'extension',
            default => 'other',
        };
    }
}
