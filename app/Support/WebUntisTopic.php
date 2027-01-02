<?php

namespace App\Support;

class WebUntisTopic
{
    public static function plainText(string $html): string
    {
        $formatted = preg_replace('/<br\s*\/?>|<\/(?:div|h[1-6]|li|p|pre|blockquote)>/i', "\n", $html);
        $text = html_entity_decode(strip_tags($formatted ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\n{3,}/', "\n\n", str_replace("\u{00a0}", ' ', $text)) ?? '');
    }

    public static function fingerprint(string $html): string
    {
        return self::fingerprints($html)[0];
    }

    /** @return array{string, string} */
    public static function fingerprints(string $html): array
    {
        $text = self::plainText($html);
        $compact = preg_replace('/[\s\p{Z}\x{0085}\x{200B}\x{FEFF}\x{00AD}]+/u', '', $text) ?? $text;
        $compact = preg_replace('/(?<=\p{L})[-\x{2010}\x{2011}](?=\p{L})/u', '', $compact) ?? $compact;

        return [
            hash('sha256', $compact),
            // Existing observations stored a whitespace-collapsed fingerprint.
            hash('sha256', trim(preg_replace('/\s+/u', ' ', $text) ?? '')),
        ];
    }
}
