<?php

namespace App\Services\Teaching;

use Illuminate\Validation\Rule;

class TeachingExplanationCatalog
{
    public const DATABASE_WORKSHOP = 'database-workshop';

    /** @return array<string, array{key: string, title: string, category: string}> */
    public static function all(): array
    {
        return [
            'binary-to-hexadecimal' => [
                'key' => 'binary-to-hexadecimal',
                'title' => 'Dual auf Hexadezimal',
                'category' => 'Zahlensysteme',
            ],
            'hexadecimal-to-binary' => [
                'key' => 'hexadecimal-to-binary',
                'title' => 'Hexadezimal auf Dual',
                'category' => 'Zahlensysteme',
            ],
            'decimal-to-hexadecimal' => [
                'key' => 'decimal-to-hexadecimal',
                'title' => 'Dezimal auf Hexadezimal',
                'category' => 'Zahlensysteme',
            ],
            'decimal-to-binary' => [
                'key' => 'decimal-to-binary',
                'title' => 'Dezimal auf Dual',
                'category' => 'Zahlensysteme',
            ],
            'binary-to-decimal' => [
                'key' => 'binary-to-decimal',
                'title' => 'Dual auf Dezimal',
                'category' => 'Zahlensysteme',
            ],
            'hexadecimal-to-decimal' => [
                'key' => 'hexadecimal-to-decimal',
                'title' => 'Hexadezimal auf Dezimal',
                'category' => 'Zahlensysteme',
            ],
            'network-fundamentals' => [
                'key' => 'network-fundamentals',
                'title' => 'Netzwerkgrundlagen und Geräte',
                'category' => 'Netzwerke',
            ],
            'network-media' => [
                'key' => 'network-media',
                'title' => 'Übertragungsmedien, LAN und WLAN',
                'category' => 'Netzwerke',
            ],
            'network-communication' => [
                'key' => 'network-communication',
                'title' => 'Datenkommunikation und Internet',
                'category' => 'Netzwerke',
            ],
            'network-addressing' => [
                'key' => 'network-addressing',
                'title' => 'IP-Adressen, Netze und Routing',
                'category' => 'Netzwerke',
            ],
            'network-protocols' => [
                'key' => 'network-protocols',
                'title' => 'Netzwerkprotokolle und Dienste',
                'category' => 'Netzwerke',
            ],
            'network-security' => [
                'key' => 'network-security',
                'title' => 'Netzwerksicherheit und Datenschutz',
                'category' => 'Netzwerke',
            ],
            'network-operations' => [
                'key' => 'network-operations',
                'title' => 'Netzwerke planen, betreiben und Störungen erkennen',
                'category' => 'Netzwerke',
            ],
            'neural-network-learning' => [
                'key' => 'neural-network-learning',
                'title' => 'Wie ein neuronales Netz lernt',
                'category' => 'Künstliche Intelligenz',
            ],
            'database-fundamentals' => [
                'key' => 'database-fundamentals',
                'title' => 'Datenbank-Labor',
                'category' => 'Datenbanken',
            ],
            'table-design' => [
                'key' => 'table-design',
                'title' => 'Tabellenentwurf',
                'category' => 'Datenbanken',
            ],
            'book-queries' => [
                'key' => 'book-queries',
                'title' => 'Abfragen',
                'category' => 'Datenbanken',
            ],
            self::DATABASE_WORKSHOP => [
                'key' => self::DATABASE_WORKSHOP,
                'title' => 'SQL-Werkstatt',
                'category' => 'Datenbanken',
            ],
            'raspberry-pi' => [
                'key' => 'raspberry-pi',
                'title' => 'Raspberry Pi',
                'category' => 'Raspberry Pi',
            ],
            'projekt-blink' => [
                'key' => 'projekt-blink',
                'title' => 'Projekt Blink',
                'category' => 'Raspberry Pi',
            ],
            'button-led' => [
                'key' => 'button-led',
                'title' => 'Button & LED - Teil 1',
                'category' => 'Raspberry Pi',
            ],
            'button-led-2' => [
                'key' => 'button-led-2',
                'title' => 'Button & LED - Teil 2',
                'category' => 'Raspberry Pi',
            ],
        ];
    }

    /** @return array{key: string, title: string, category: string}|null */
    public static function find(?string $key): ?array
    {
        return self::all()[$key ?? ''] ?? null;
    }

    public static function selectionRules(): array
    {
        return [
            'keys' => ['required', 'array', 'list', 'min:1', 'max:'.count(self::all())],
            'keys.*' => ['required', 'string', 'distinct', Rule::in(array_keys(self::all()))],
        ];
    }

    /** @return array{workspace_account?: string} */
    public static function workspaceProps(?string $key, ?string $account): array
    {
        return $key === self::DATABASE_WORKSHOP && $account !== null && $account !== ''
            ? ['workspace_account' => $account] : [];
    }
}
