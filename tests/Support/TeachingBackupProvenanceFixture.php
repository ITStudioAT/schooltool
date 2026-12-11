<?php

namespace Tests\Support;

use App\Models\TeachingBackup;
use App\Services\TeachingBackupService;
use Illuminate\Support\Facades\Storage;

final class TeachingBackupProvenanceFixture
{
    public static function authorize(TeachingBackup $backup, ?string $originalDigest = null): array
    {
        $storedDigest = hash('sha256', Storage::disk($backup->disk)->get($backup->path));
        $originalDigest ??= $storedDigest;
        self::register((int) $backup->school_id, (int) $backup->schoolyear_id, $originalDigest);
        $proof = app(TeachingBackupService::class)->preview($backup)['archive_provenance']['legacy_trusted_reference'];

        return ['legacy_archive_sha256' => $storedDigest, 'legacy_trusted_reference' => $proof];
    }

    public static function register(int $schoolId, int $schoolyearId, string $digest): void
    {
        $keyPair = sodium_crypto_sign_keypair();
        $keyId = 'independent-test-signer';
        $evidenceId = 'test-inventory-record';
        $message = implode("\n", ['schooltool/teaching-backup/legacy-provenance/v1', $keyId, $evidenceId, $schoolId, $schoolyearId, $digest]);
        $signature = sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey($keyPair));
        config([
            'teaching_backups.legacy_provenance_keys' => [$keyId => base64_encode(sodium_crypto_sign_publickey($keyPair))],
            'teaching_backups.legacy_provenance_references' => [[
                'key_id' => $keyId,
                'evidence_id' => $evidenceId,
                'school_id' => $schoolId,
                'schoolyear_id' => $schoolyearId,
                'sha256' => $digest,
                'signature' => base64_encode($signature),
            ]],
        ]);
    }
}
