<?php

namespace App\Services;

use App\Exceptions\TeachingBackupKeyUnavailable;
use JsonException;

final class TeachingBackupEnvelope
{
    public const EXTENSION = 'schooltool-backup';

    public const MAX_PLAINTEXT_BYTES = 260 * 1024 * 1024;

    public const MAX_ENVELOPE_BYTES = self::MAX_PLAINTEXT_BYTES + 32 * 1024;

    public const MAGIC = "STBACKUP\x01";

    private const CHUNK_BYTES = 1024 * 1024;

    private const LOCAL_KEY_ID = 'local-app-key';

    private const KEY_ID_PATTERN = '/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,31}\z/';

    private const SIGNATURE_DOMAIN = "schooltool/teaching-backup-signed-v1\x00";

    private const INVALID = 'The teaching backup envelope is invalid or cannot be authenticated.';

    public function recognizes(string $path): bool
    {
        $input = @fopen($path, 'rb');
        if ($input === false) {
            return false;
        }

        try {
            return fread($input, strlen(self::MAGIC)) === self::MAGIC;
        } finally {
            fclose($input);
        }
    }

    /** @return array{file: TeachingBackupTemporaryFile, integrity: array{sha256: string, origin: string, key_id: string, signing_key_id: string}} */
    public function seal(string $path, bool $legacy = false): array
    {
        $this->assertSodium();
        $keyId = $this->activeKeyId();
        $key = $this->key($keyId);
        try {
            [$signingKeyId, $signingKey] = $this->signingIdentity();
            $file = new TeachingBackupTemporaryFile;
            [$state, $streamHeader] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
            $origin = $legacy ? 'legacy' : 'schooltool';
            $header = self::MAGIC.chr(strlen($keyId)).$keyId.($legacy ? 'L' : 'S').chr(strlen($signingKeyId)).$signingKeyId.$streamHeader;

            $sha256 = $this->transform($path, $file->path, function ($input, $output) use (&$state, $header, $signingKey): string {
                $this->write($output, $header);
                $hash = hash_init('sha256');
                $totalBytes = 0;
                while (! feof($input)) {
                    $chunk = fread($input, self::CHUNK_BYTES);
                    if ($chunk === false || ($chunk === '' && ! feof($input))) {
                        throw new JsonException(self::INVALID);
                    }
                    if ($chunk === '') {
                        break;
                    }
                    $totalBytes += strlen($chunk);
                    if ($totalBytes > self::MAX_PLAINTEXT_BYTES) {
                        throw new JsonException(self::INVALID);
                    }
                    hash_update($hash, $chunk);
                    $this->writeFrame($output, $state, $header, $chunk, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
                }
                $this->writeFrame($output, $state, $header, '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
                $length = ftell($output);
                if ($length === false || ! fflush($output)) {
                    throw new JsonException(self::INVALID);
                }
                $message = $this->signatureMessage($output, $length);
                $this->write($output, sodium_crypto_sign_detached($message, $signingKey));

                return hash_final($hash);
            });

            return ['file' => $file, 'integrity' => ['sha256' => $sha256, 'origin' => $origin, 'key_id' => $keyId, 'signing_key_id' => $signingKeyId]];
        } finally {
            sodium_memzero($key);
            if (isset($signingKey)) {
                sodium_memzero($signingKey);
            }
            if (isset($state)) {
                sodium_memzero($state);
            }
        }
    }

    public function assertCanSeal(): void
    {
        $this->assertSodium();
        $key = $this->key($this->activeKeyId());
        sodium_memzero($key);
        [, $key] = $this->signingIdentity();
        sodium_memzero($key);
    }

    private function activeKeyId(): string
    {
        $keyId = config('teaching_backups.active_key');
        if ($keyId === null && app()->environment(['local', 'testing'])) {
            return self::LOCAL_KEY_ID;
        }
        if (! is_string($keyId) || ! preg_match(self::KEY_ID_PATTERN, $keyId)) {
            throw new TeachingBackupKeyUnavailable('Configure an active teaching backup encryption key.');
        }

        return $keyId;
    }

    /** @return array{file: TeachingBackupTemporaryFile, integrity: array{sha256: string, origin: string, key_id: string, signing_key_id: string}} */
    public function open(string $path): array
    {
        $this->assertSodium();
        $file = new TeachingBackupTemporaryFile;
        $integrity = $this->transform($path, $file->path, fn ($input, $output): array => $this->decrypt($input, $output));

        return ['file' => $file, 'integrity' => $integrity];
    }

    /** @param resource $input @param resource|null $output */
    private function decrypt($input, $output): array
    {
        [$header, $keyId, $origin, $signingKeyId, $streamHeader] = $this->verifiedHeader($input);
        if (fseek($input, strlen($header)) !== 0) {
            throw new JsonException(self::INVALID);
        }
        $key = $this->key($keyId);
        try {
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($streamHeader, $key);
            $sha256 = $this->readFrames($input, $output, $state, $header);

            return ['sha256' => $sha256, 'origin' => $origin, 'key_id' => $keyId, 'signing_key_id' => $signingKeyId];
        } finally {
            sodium_memzero($key);
            if (isset($state)) {
                sodium_memzero($state);
            }
        }
    }

    public function assertStoredIntegrity(string $path, array $expected): void
    {
        $this->assertSodium();
        $input = @fopen($path, 'rb');
        if ($input === false) {
            throw new JsonException(self::INVALID);
        }
        try {
            $actual = $this->decrypt($input, null);
            foreach ($actual as $key => $value) {
                if ($value !== ($expected[$key] ?? null)) {
                    throw new JsonException(self::INVALID);
                }
            }
        } finally {
            fclose($input);
        }
    }

    /** @return array{origin: string, key_id: string, signing_key_id: string} */
    public function verify(string $path): array
    {
        $this->assertSodium();
        $input = @fopen($path, 'rb');
        if ($input === false) {
            throw new JsonException(self::INVALID);
        }

        try {
            [, $keyId, $origin, $signingKeyId] = $this->verifiedHeader($input);

            return ['origin' => $origin, 'key_id' => $keyId, 'signing_key_id' => $signingKeyId];
        } finally {
            fclose($input);
        }
    }

    public function usesVerificationKey(string $key): bool
    {
        $configured = config('teaching_backups.verification_keys');
        $keys = is_string($configured) ? json_decode($configured, true) : $configured;
        foreach (is_array($keys) ? $keys : [] as $encoded) {
            if (is_string($encoded) && hash_equals($key, base64_decode($encoded, true) ?: '')) {
                return true;
            }
        }

        if (app()->environment(['local', 'testing'])) {
            try {
                return hash_equals($key, $this->verificationKey(self::LOCAL_KEY_ID));
            } catch (TeachingBackupKeyUnavailable) {
                return false;
            }
        }

        return false;
    }

    /** @param resource $input @return array{string, string, string, string, string} */
    private function verifiedHeader($input): array
    {
        $magic = $this->read($input, strlen(self::MAGIC));
        if ($magic !== self::MAGIC) {
            throw new JsonException(self::INVALID);
        }
        $keyId = $this->readKeyId($input);
        $origin = $this->read($input, 1);
        if (! in_array($origin, ['L', 'S'], true)) {
            throw new JsonException(self::INVALID);
        }
        $signingKeyId = $this->readKeyId($input);
        $streamHeader = $this->read($input, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        $header = $magic.chr(strlen($keyId)).$keyId.$origin.chr(strlen($signingKeyId)).$signingKeyId.$streamHeader;
        $size = fstat($input)['size'] ?? 0;
        $signedLength = $size - SODIUM_CRYPTO_SIGN_BYTES;
        if ($size > self::MAX_ENVELOPE_BYTES || $signedLength < strlen($header) + 4 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
            throw new JsonException(self::INVALID);
        }
        $message = $this->signatureMessage($input, $signedLength);
        $signature = $this->read($input, SODIUM_CRYPTO_SIGN_BYTES);
        if (fread($input, 1) !== '' || ! feof($input) || ! sodium_crypto_sign_verify_detached($signature, $message, $this->verificationKey($signingKeyId))) {
            throw new JsonException(self::INVALID);
        }

        return [$header, $keyId, $origin === 'L' ? 'legacy' : 'schooltool', $signingKeyId, $streamHeader];
    }

    /** @param resource $input */
    private function readKeyId($input): string
    {
        $length = ord($this->read($input, 1));
        if ($length < 1 || $length > 32) {
            throw new JsonException(self::INVALID);
        }
        $keyId = $this->read($input, $length);
        if (! preg_match(self::KEY_ID_PATTERN, $keyId)) {
            throw new JsonException(self::INVALID);
        }

        return $keyId;
    }

    /** @param resource $stream */
    private function signatureMessage($stream, int $length): string
    {
        if (! rewind($stream)) {
            throw new JsonException(self::INVALID);
        }
        $hash = sodium_crypto_generichash_init('', 64);
        for ($remaining = $length; $remaining > 0; $remaining -= strlen($chunk)) {
            $chunk = $this->read($stream, min(self::CHUNK_BYTES, $remaining));
            sodium_crypto_generichash_update($hash, $chunk);
        }

        return self::SIGNATURE_DOMAIN.sodium_crypto_generichash_final($hash, 64);
    }

    /** @param resource $input @param resource|null $output */
    private function readFrames($input, $output, string &$state, string $header): string
    {
        $hash = hash_init('sha256');
        $totalBytes = 0;
        $overhead = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
        while (true) {
            $sizeBytes = $this->read($input, 4);
            $size = unpack('Nsize', $sizeBytes)['size'];
            if ($size < $overhead || $size > self::CHUNK_BYTES + $overhead) {
                throw new JsonException(self::INVALID);
            }
            $frame = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $this->read($input, $size), $header.$sizeBytes);
            if ($frame === false) {
                throw new JsonException(self::INVALID);
            }
            [$chunk, $tag] = $frame;
            if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                $this->read($input, SODIUM_CRYPTO_SIGN_BYTES);
                if ($chunk !== '' || fread($input, 1) !== '' || ! feof($input)) {
                    throw new JsonException(self::INVALID);
                }

                return hash_final($hash);
            }
            $totalBytes += strlen($chunk);
            if ($chunk === '' || $tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE || $totalBytes > self::MAX_PLAINTEXT_BYTES) {
                throw new JsonException(self::INVALID);
            }
            hash_update($hash, $chunk);
            if ($output !== null) {
                $this->write($output, $chunk);
            }
        }
    }

    /** @param resource $output */
    private function writeFrame($output, string &$state, string $header, string $chunk, int $tag): void
    {
        $size = pack('N', strlen($chunk) + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);
        $this->write($output, $size.sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, $header.$size, $tag));
    }

    private function key(string $keyId): string
    {
        if ($keyId === self::LOCAL_KEY_ID && app()->environment(['local', 'testing'])) {
            return $this->localDerivedKey('encryption');
        }

        return $this->ringKey('keys', $keyId, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES);
    }

    /** @return array{string, string} */
    private function signingIdentity(): array
    {
        $keyId = config('teaching_backups.signing_key_id');
        if ($keyId === null && app()->environment(['local', 'testing'])) {
            $keyId = self::LOCAL_KEY_ID;
            $seed = $this->localDerivedKey('signing');
        } else {
            if (! is_string($keyId) || ! preg_match(self::KEY_ID_PATTERN, $keyId) || $keyId === self::LOCAL_KEY_ID) {
                throw new TeachingBackupKeyUnavailable('Configure a teaching backup signing key ID.');
            }
            $encoded = config('teaching_backups.signing_seed');
            $seed = is_string($encoded) ? base64_decode($encoded, true) : false;
            if ($seed === false || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
                throw new TeachingBackupKeyUnavailable('Configure a teaching backup signing seed.');
            }
        }

        try {
            $pair = sodium_crypto_sign_seed_keypair($seed);
            if ($keyId !== self::LOCAL_KEY_ID && ! hash_equals(sodium_crypto_sign_publickey($pair), $this->verificationKey($keyId))) {
                throw new TeachingBackupKeyUnavailable('The configured teaching backup signing seed does not match the public verification key.');
            }

            return [$keyId, sodium_crypto_sign_secretkey($pair)];
        } finally {
            sodium_memzero($seed);
            if (isset($pair)) {
                sodium_memzero($pair);
            }
        }
    }

    private function verificationKey(string $keyId): string
    {
        if ($keyId === self::LOCAL_KEY_ID && app()->environment(['local', 'testing'])) {
            $seed = $this->localDerivedKey('signing');
            try {
                $pair = sodium_crypto_sign_seed_keypair($seed);

                return sodium_crypto_sign_publickey($pair);
            } finally {
                sodium_memzero($seed);
                if (isset($pair)) {
                    sodium_memzero($pair);
                }
            }
        }

        return $this->ringKey('verification_keys', $keyId, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
    }

    private function localDerivedKey(string $purpose): string
    {
        $applicationKey = config('app.key');
        if (is_string($applicationKey) && str_starts_with($applicationKey, 'base64:')) {
            $applicationKey = base64_decode(substr($applicationKey, 7), true);
        }
        if (! is_string($applicationKey) || strlen($applicationKey) < 32) {
            throw new TeachingBackupKeyUnavailable('The teaching backup key is unavailable.');
        }

        return hash_hkdf('sha256', $applicationKey, 32, 'schooltool/teaching-backup/local-'.$purpose.'-v1');
    }

    private function ringKey(string $ring, string $keyId, int $length): string
    {
        $keyring = config('teaching_backups.'.$ring);
        $keys = is_string($keyring) ? json_decode($keyring, true) : $keyring;
        $value = is_array($keys) && $keyId !== self::LOCAL_KEY_ID ? ($keys[$keyId] ?? null) : null;
        $key = is_string($value) ? base64_decode($value, true) : false;
        if (! is_string($key) || strlen($key) !== $length) {
            throw new TeachingBackupKeyUnavailable('The teaching backup key is unavailable.');
        }

        return $key;
    }

    private function assertSodium(): void
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            throw new TeachingBackupKeyUnavailable('The Sodium PHP extension is required for teaching backup encryption.');
        }
    }

    /** @param resource $input */
    private function read($input, int $length): string
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            $part = fread($input, $length - strlen($bytes));
            if (! is_string($part) || $part === '') {
                throw new JsonException(self::INVALID);
            }
            $bytes .= $part;
        }

        return $bytes;
    }

    /** @param resource $output */
    private function write($output, string $bytes): void
    {
        $offset = 0;
        while ($offset < strlen($bytes)) {
            $written = fwrite($output, substr($bytes, $offset));
            if ($written === false || $written === 0) {
                throw new JsonException(self::INVALID);
            }
            $offset += $written;
        }
    }

    private function transform(string $source, string $destination, callable $transform): mixed
    {
        $input = @fopen($source, 'rb');
        $output = @fopen($destination, 'w+b');
        try {
            if ($input === false || $output === false) {
                throw new JsonException(self::INVALID);
            }
            $result = $transform($input, $output);
            if (! fflush($output)) {
                throw new JsonException(self::INVALID);
            }

            return $result;
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
        }
    }
}
