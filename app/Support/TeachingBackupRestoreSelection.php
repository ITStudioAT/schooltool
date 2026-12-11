<?php

namespace App\Support;

use Illuminate\Http\Request;

final class TeachingBackupRestoreSelection
{
    public const MISSING_PORTAL_FILES = ['confirm_missing_only' => true];

    public const LEGACY_DIGEST = 'legacy_archive_sha256';

    public const LEGACY_REFERENCE = 'legacy_trusted_reference';

    public const LEGACY_FIELDS = self::LEGACY_DIGEST.','.self::LEGACY_REFERENCE;

    /** @return array{legacy_archive_sha256?: string, legacy_trusted_reference?: string} */
    public static function validatedLegacy(Request $request, bool $confirmation = false, bool $missingFilesOnly = false): array
    {
        $prefix = $confirmation ? 'context.' : '';
        $rules = ['sometimes', 'required', 'regex:/\A[a-f0-9]{64}\z/'];
        $input = $request->validate([
            $prefix.self::LEGACY_DIGEST => $rules,
            $prefix.self::LEGACY_REFERENCE => $missingFilesOnly ? ['prohibited'] : $rules,
        ]);
        $values = $confirmation ? ($input['context'] ?? []) : $input;

        return array_intersect_key($values, array_flip([self::LEGACY_DIGEST, self::LEGACY_REFERENCE]));
    }

    /** @return array{courses: list<int>, curricula: list<int>, settings: list<string>, overwrite_existing: bool, legacy_archive_sha256?: string, legacy_trusted_reference?: string} */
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
            $selection = $request->validate(['context' => ['present', 'array:courses,curricula,settings,overwrite_existing,'.self::LEGACY_FIELDS], ...$contextRules])['context'];
        } else {
            $selection = $request->validate($rules);
        }

        return [
            'courses' => array_map('intval', array_values($selection['courses'] ?? [])),
            'curricula' => array_map('intval', array_values($selection['curricula'] ?? [])),
            'settings' => array_values($selection['settings'] ?? []),
            'overwrite_existing' => (bool) ($selection['overwrite_existing'] ?? false),
            ...self::validatedLegacy($request, $confirmation),
        ];
    }
}
