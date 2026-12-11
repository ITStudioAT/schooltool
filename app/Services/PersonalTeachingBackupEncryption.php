<?php

namespace App\Services;

use App\Exceptions\PersonalTeachingBackupKeyUnavailable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use JsonException;
use SensitiveParameter;

final class PersonalTeachingBackupEncryption
{
    public const PREFIX = 'schooltool-personal-backup:';

    public const PAYLOAD = 'record';

    public const FILE = 'file';

    private const KEY_ID = '/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,31}\z/';

    public function encrypt(#[SensitiveParameter] array $payload, string $purpose, #[SensitiveParameter] ?string $legacyApplicationKey = null): string
    {
        $keyId = config('personal_teaching_backups.active_key');
        if (! is_string($keyId) || ! preg_match(self::KEY_ID, $keyId)) {
            throw new PersonalTeachingBackupKeyUnavailable('Configure the active personal teaching backup key.');
        }

        $key = $this->key($keyId);
        $header = $this->header($purpose, $keyId);
        try {
            $this->assertDedicated($key, $legacyApplicationKey);
            $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($json, $header, $nonce, $key);

            return $header.base64_encode($nonce.$ciphertext);
        } finally {
            sodium_memzero($key);
        }
    }

    public function decrypt(#[SensitiveParameter] string $value, string $purpose, bool $requireDedicatedKey = false): array
    {
        if (! str_starts_with($value, self::PREFIX)) {
            if ($requireDedicatedKey) {
                throw new DecryptException('A dedicated personal teaching backup key is required.');
            }

            return $this->decode(Crypt::decryptString($value));
        }

        [$version, $storedPurpose, $keyId, $encoded] = array_pad(explode(':', substr($value, strlen(self::PREFIX)), 4), 4, '');
        if ($version !== '1' || $storedPurpose !== $purpose || ! preg_match(self::KEY_ID, $keyId)) {
            throw new DecryptException('Invalid personal teaching backup envelope.');
        }

        $key = $this->key($keyId);
        try {
            if ($requireDedicatedKey) {
                $this->assertDedicated($key);
            }
            $data = base64_decode($encoded, true);
            $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
            if ($data === false || strlen($data) < $nonceLength + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
                throw new DecryptException('Invalid personal teaching backup envelope.');
            }

            $json = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                substr($data, $nonceLength), $this->header($purpose, $keyId), substr($data, 0, $nonceLength), $key,
            );
            if ($json === false) {
                throw new DecryptException('Personal teaching backup authentication failed.');
            }

            return $this->decode($json);
        } finally {
            sodium_memzero($key);
        }
    }

    private function header(string $purpose, string $keyId): string
    {
        return self::PREFIX."1:{$purpose}:{$keyId}:";
    }

    /** @return array<string, mixed> */
    private function decode(#[SensitiveParameter] string $json): array
    {
        $value = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            throw new DecryptException('Invalid personal teaching backup payload.');
        }

        return $value;
    }

    private function key(string $keyId): string
    {
        if (! extension_loaded('sodium')) {
            throw new PersonalTeachingBackupKeyUnavailable('Sodium is required for personal teaching backups.');
        }

        $key = $this->decodeKey($this->ring('personal_teaching_backups.keys')[$keyId] ?? null);
        if ($key === null || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new PersonalTeachingBackupKeyUnavailable('The personal teaching backup key is unavailable.');
        }

        return $key;
    }

    private function assertDedicated(#[SensitiveParameter] string $key, #[SensitiveParameter] ?string $legacyApplicationKey = null): void
    {
        if ($legacyApplicationKey !== null && hash_equals($key, $legacyApplicationKey)) {
            throw new PersonalTeachingBackupKeyUnavailable('A personal teaching backup key must differ from the historical application key.');
        }
        $applicationKeys = [config('app.key'), ...(array) config('app.previous_keys', [])];
        foreach ($applicationKeys as $applicationKey) {
            if (is_string($applicationKey)) {
                $decoded = str_starts_with($applicationKey, 'base64:') ? $this->decodeKey(substr($applicationKey, 7)) : $applicationKey;
                if ($decoded !== null && hash_equals($key, $decoded)) {
                    throw new PersonalTeachingBackupKeyUnavailable('A personal teaching backup key must differ from the application keys.');
                }
            }
        }

        $otherKeys = [...array_values($this->ring('teaching_backups.keys')), ...array_values($this->ring('admin-security-audit.keys')),
            config('teaching_backups.signing_seed')];
        foreach ($otherKeys as $encoded) {
            $decoded = $this->decodeKey($encoded);
            if ($decoded !== null && hash_equals($key, $decoded)) {
                throw new PersonalTeachingBackupKeyUnavailable('A personal teaching backup key must differ from school backup and audit keys.');
            }
        }
    }

    private function ring(string $configKey): array
    {
        $configuration = config($configKey);
        if (! is_string($configuration)) {
            return [];
        }
        try {
            $keys = json_decode($configuration, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($keys) ? $keys : [];
    }

    private function decodeKey(#[SensitiveParameter] mixed $encoded): ?string
    {
        $decoded = is_string($encoded) ? base64_decode($encoded, true) : false;

        return $decoded === false ? null : $decoded;
    }
}
