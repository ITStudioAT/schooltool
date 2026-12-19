<?php

namespace App\Services;

use App\Exceptions\PersonalTeachingBackupKeyUnavailable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use JsonException;
use RuntimeException;
use SensitiveParameter;

final class PersonalTeachingBackupEncryption
{
    public const PREFIX = 'schooltool-personal-backup:';

    public const PAYLOAD = 'record';

    public const FILE = 'file';

    private const KEY_ID = '/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,31}\z/';

    private const BASE64_CHUNK_BYTES = 3 * 256 * 1024;

    private const BASE64_CHUNK_CHARACTERS = 4 * 256 * 1024;

    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function archiveKeyIds(): array
    {
        return array_keys($this->ring('personal_teaching_backups.keys'));
    }

    public function activeKeyId(): string
    {
        $keyId = config('personal_teaching_backups.active_key');
        if (! is_string($keyId) || ! preg_match(self::KEY_ID, $keyId)) {
            throw new PersonalTeachingBackupKeyUnavailable('Configure the active personal teaching backup key.');
        }

        return $keyId;
    }

    public function archiveKeyPair(string $keyId): string
    {
        $key = $this->key($keyId);
        try {
            $this->assertDedicated($key);
            $seed = hash_hkdf('sha256', $key, SODIUM_CRYPTO_BOX_SEEDBYTES, 'schooltool/personal-teaching-backup/portable-archive/v2');
            try {
                return sodium_crypto_box_seed_keypair($seed);
            } finally {
                sodium_memzero($seed);
            }
        } finally {
            sodium_memzero($key);
        }
    }

    public function encrypt(#[SensitiveParameter] array $payload, string $purpose, #[SensitiveParameter] ?string $legacyApplicationKey = null): string
    {
        return $this->encryptJson(json_encode($payload, self::JSON_FLAGS), $purpose, $legacyApplicationKey);
    }

    public function exportRecord(#[SensitiveParameter] string $record, array $metadata): string
    {
        return $this->encryptJson($this->portableJson($record, $metadata), self::FILE);
    }

    private function portableJson(#[SensitiveParameter] string $record, array $metadata): string
    {
        $recordJson = $this->decryptJson($record, self::PAYLOAD);
        $firstCharacter = $recordJson[strspn($recordJson, " \t\n\r")] ?? "\0";
        if (! str_contains('[{', $firstCharacter) || ! json_validate($recordJson)) {
            throw new DecryptException('Invalid personal teaching backup payload.');
        }

        $portableJson = substr(json_encode($metadata, self::JSON_FLAGS), 0, -1).',"payload":'.$recordJson;
        unset($recordJson);

        return $portableJson.'}';
    }

    private function encryptJson(#[SensitiveParameter] string $json, string $purpose, #[SensitiveParameter] ?string $legacyApplicationKey = null): string
    {
        $keyId = $this->activeKeyId();
        $key = $this->key($keyId);
        $header = $this->header($purpose, $keyId);
        try {
            $this->assertDedicated($key, $legacyApplicationKey);
            $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($json, $header, $nonce, $key);
            unset($json);

            $stream = fopen('php://temp/maxmemory:2097152', 'w+b');
            if ($stream === false) {
                throw new RuntimeException('Unable to stage the encrypted personal backup.');
            }

            try {
                $this->writeStagedPart($stream, $header.base64_encode($nonce));
                // The 24-byte nonce and each full chunk end on a Base64 group boundary.
                $length = strlen($ciphertext);
                for ($offset = 0; $offset < $length; $offset += self::BASE64_CHUNK_BYTES) {
                    $this->writeStagedPart($stream, base64_encode(substr($ciphertext, $offset, self::BASE64_CHUNK_BYTES)));
                }
                unset($ciphertext);

                return $this->readStagedData($stream);
            } finally {
                fclose($stream);
            }
        } finally {
            sodium_memzero($key);
        }
    }

    public function decrypt(#[SensitiveParameter] string $value, string $purpose, bool $requireDedicatedKey = false): array
    {
        return $this->decode($this->decryptJson($value, $purpose, $requireDedicatedKey));
    }

    private function decryptJson(#[SensitiveParameter] string $value, string $purpose, bool $requireDedicatedKey = false): string
    {
        if (! str_starts_with($value, self::PREFIX)) {
            if ($requireDedicatedKey) {
                throw new DecryptException('A dedicated personal teaching backup key is required.');
            }

            return Crypt::decryptString($value);
        }

        [, $version, $storedPurpose, $keyId] = array_pad(explode(':', substr($value, 0, 100), 5), 4, '');
        if ($version !== '1' || $storedPurpose !== $purpose || ! preg_match(self::KEY_ID, $keyId)) {
            throw new DecryptException('Invalid personal teaching backup envelope.');
        }
        $header = $this->header($purpose, $keyId);
        if (! str_starts_with($value, $header)) {
            throw new DecryptException('Invalid personal teaching backup envelope.');
        }

        $key = $this->key($keyId);
        try {
            if ($requireDedicatedKey) {
                $this->assertDedicated($key);
            }
            [$nonce, $ciphertext] = $this->decodeCiphertext($value, strlen($header));
            $json = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ciphertext, $header, $nonce, $key);
            unset($ciphertext);
            if ($json === false) {
                throw new DecryptException('Personal teaching backup authentication failed.');
            }

            return $json;
        } finally {
            sodium_memzero($key);
        }
    }

    /** @return array{string, string} */
    private function decodeCiphertext(#[SensitiveParameter] string $value, int $offset): array
    {
        $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        $encodedNonceLength = intdiv($nonceLength, 3) * 4;
        $nonce = base64_decode(substr($value, $offset, $encodedNonceLength), true);
        if ($nonce === false || strlen($nonce) !== $nonceLength) {
            return $this->decodeWholeEnvelope($value, $offset);
        }

        $stream = fopen('php://temp/maxmemory:2097152', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Unable to stage the encrypted personal backup.');
        }

        try {
            $length = strlen($value);
            for ($start = $offset + $encodedNonceLength; $start < $length; $start += self::BASE64_CHUNK_CHARACTERS) {
                $part = base64_decode(substr($value, $start, self::BASE64_CHUNK_CHARACTERS), true);
                if ($part === false || ($start + self::BASE64_CHUNK_CHARACTERS < $length && strlen($part) !== self::BASE64_CHUNK_BYTES)) {
                    return $this->decodeWholeEnvelope($value, $offset);
                }
                $this->writeStagedPart($stream, $part);
            }

            $ciphertext = $this->readStagedData($stream);
            if (strlen($ciphertext) < SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
                throw new DecryptException('Invalid personal teaching backup envelope.');
            }

            return [$nonce, $ciphertext];
        } finally {
            fclose($stream);
        }
    }

    /** @return array{string, string} */
    private function decodeWholeEnvelope(#[SensitiveParameter] string $value, int $offset): array
    {
        $data = base64_decode(substr($value, $offset), true);
        $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($data === false || strlen($data) < $nonceLength + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            throw new DecryptException('Invalid personal teaching backup envelope.');
        }

        return [substr($data, 0, $nonceLength), substr($data, $nonceLength)];
    }

    /** @param resource $stream */
    private function writeStagedPart($stream, string $part): void
    {
        if (fwrite($stream, $part) !== strlen($part)) {
            throw new RuntimeException('Unable to write the staged encrypted personal backup.');
        }
    }

    /** @param resource $stream */
    private function readStagedData($stream): string
    {
        $length = ftell($stream);
        $data = rewind($stream) ? stream_get_contents($stream) : false;
        if ($data === false || strlen($data) !== $length) {
            throw new RuntimeException('Unable to read the staged encrypted personal backup.');
        }

        return $data;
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
