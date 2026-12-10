<?php

namespace App\Support;

use Illuminate\Http\Request;

final class TeachingBackupRestoreSelection
{
    public const MISSING_PORTAL_FILES = ['confirm_missing_only' => true];

    /** @return array{courses: list<int>, curricula: list<int>, settings: list<string>, overwrite_existing: bool} */
    public static function validated(Request $request, bool $confirmation = false): array
    {
        $rules = [
            'courses' => ['sometimes', 'array'],
            'courses.*' => ['integer'],
            'curricula' => ['sometimes', 'array'],
            'curricula.*' => ['integer'],
            'settings' => ['sometimes', 'array'],
            'settings.*' => ['string'],
            'overwrite_existing' => ['sometimes', 'boolean'],
        ];

        if ($confirmation) {
            $contextRules = collect($rules)->mapWithKeys(fn (array $rules, string $key): array => ['context.'.$key => $rules])->all();
            $selection = $request->validate(['context' => ['present', 'array:courses,curricula,settings,overwrite_existing'], ...$contextRules])['context'];
        } else {
            $selection = $request->validate($rules);
        }

        return [
            'courses' => array_map('intval', array_values($selection['courses'] ?? [])),
            'curricula' => array_map('intval', array_values($selection['curricula'] ?? [])),
            'settings' => array_values($selection['settings'] ?? []),
            'overwrite_existing' => (bool) ($selection['overwrite_existing'] ?? false),
        ];
    }
}
