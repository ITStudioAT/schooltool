<?php

namespace App\Services;

use App\Models\TeachingBackup;

final class TeachingBackupLegacyProvenance
{
    private const DOMAIN = 'schooltool/teaching-backup/legacy-provenance/v1';

    private const REFERENCE_LABEL = '/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,63}\z/';

    public function __construct(private readonly TeachingBackupEnvelope $envelope) {}

    /** @return ?array{token: string, key_id: string, evidence_id: string, sha256: string} */
    public function referenceFor(TeachingBackup $backup, array $payload): ?array
    {
        $storedDigest = $payload['_archive_legacy_sha256'] ?? null;
        if (! is_string($storedDigest) || ! function_exists('sodium_crypto_sign_verify_detached')) {
            return null;
        }

        // A later wrapper authenticates its contents, while the independent signature attests the original bytes.
        $originalDigest = $payload['_archive_integrity']['sha256'] ?? $storedDigest;
        $references = $this->configuration('legacy_provenance_references');
        $keys = $this->configuration('legacy_provenance_keys');
        foreach ($references as $reference) {
            if (! is_array($reference)
                || ($reference['school_id'] ?? null) !== (int) $backup->school_id
                || ($reference['schoolyear_id'] ?? null) !== (int) $backup->schoolyear_id
                || ! is_string($reference['sha256'] ?? null)
                || ! hash_equals($originalDigest, $reference['sha256'])) {
                continue;
            }
            $keyId = $reference['key_id'] ?? null;
            $evidenceId = $reference['evidence_id'] ?? null;
            if (! is_string($keyId) || ! preg_match(self::REFERENCE_LABEL, $keyId)
                || ! is_string($evidenceId) || ! preg_match(self::REFERENCE_LABEL, $evidenceId)) {
                continue;
            }
            $key = $this->decode($keys[$keyId] ?? null, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
            $signature = $this->decode($reference['signature'] ?? null, SODIUM_CRYPTO_SIGN_BYTES);
            if ($key === null || $signature === null || $this->envelope->usesVerificationKey($key)) {
                continue;
            }

            $message = implode("\n", [self::DOMAIN, $keyId, $evidenceId, $backup->school_id, $backup->schoolyear_id, $originalDigest]);
            if (sodium_crypto_sign_verify_detached($signature, $message, $key)) {
                return [
                    'token' => hash('sha256', $message."\n".$key),
                    'key_id' => $keyId,
                    'evidence_id' => $evidenceId,
                    'sha256' => $originalDigest,
                ];
            }
        }

        return null;
    }

    private function configuration(string $name): array
    {
        $configuration = config('teaching_backups.'.$name);
        $values = is_string($configuration) ? json_decode($configuration, true) : $configuration;

        return is_array($values) ? $values : [];
    }

    private function decode(mixed $value, int $length): ?string
    {
        $bytes = is_string($value) ? base64_decode($value, true) : false;

        return is_string($bytes) && strlen($bytes) === $length ? $bytes : null;
    }
}
