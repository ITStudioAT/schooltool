<?php

namespace App\Services;

use RuntimeException;

final class AdminSecurityAuditArchiveEncryption
{
    private const PREFIX = "STAUDIT\x01";

    private const VALID_KEY_ID = '/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,31}\z/';

    public function assertCanEncrypt(): void
    {
        $key = $this->key($this->activeKeyId());
        $appKey = (string) config('app.key');
        if (str_starts_with($appKey, 'base64:')) {
            $appKey = base64_decode(substr($appKey, 7), true) ?: '';
        }
        $reused = hash_equals($appKey, $key);
        sodium_memzero($key);
        if ($reused) {
            throw new RuntimeException('The audit archive key must differ from the application key.');
        }
    }

    public function encrypt(#[\SensitiveParameter] string $plaintext): string
    {
        $keyId = $this->activeKeyId();
        $key = $this->key($keyId);
        $header = self::PREFIX.chr(strlen($keyId)).$keyId;
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        try {
            return $header.$nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $header, $nonce, $key);
        } finally {
            sodium_memzero($key);
        }
    }

    public function recognizes(string $ciphertext): bool
    {
        return str_starts_with($ciphertext, self::PREFIX);
    }

    public function decrypt(string $ciphertext): string
    {
        $prefixLength = strlen(self::PREFIX);
        if (! $this->recognizes($ciphertext) || strlen($ciphertext) <= $prefixLength) {
            throw new RuntimeException('Invalid audit archive envelope.');
        }

        $keyIdLength = ord($ciphertext[$prefixLength]);
        $headerLength = $prefixLength + 1 + $keyIdLength;
        $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($keyIdLength < 1 || $keyIdLength > 32
            || strlen($ciphertext) < $headerLength + $nonceLength + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            throw new RuntimeException('Invalid audit archive envelope.');
        }

        $key = $this->key(substr($ciphertext, $prefixLength + 1, $keyIdLength));
        try {
            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                substr($ciphertext, $headerLength + $nonceLength),
                substr($ciphertext, 0, $headerLength),
                substr($ciphertext, $headerLength, $nonceLength),
                $key,
            );
            if ($plaintext === false) {
                throw new RuntimeException('Audit archive authentication failed.');
            }

            return $plaintext;
        } finally {
            sodium_memzero($key);
        }
    }

    private function activeKeyId(): string
    {
        $keyId = config('admin-security-audit.active_key');
        if (! is_string($keyId) || ! preg_match(self::VALID_KEY_ID, $keyId)) {
            throw new RuntimeException('An active audit archive key must be configured.');
        }

        return $keyId;
    }

    private function key(string $keyId): string
    {
        $configured = config('admin-security-audit.keys');
        $keys = is_string($configured) ? json_decode($configured, true, 512, JSON_THROW_ON_ERROR) : null;
        $encoded = $keys[$keyId] ?? null;
        $key = is_string($encoded) ? base64_decode($encoded, true) : false;
        if (! preg_match(self::VALID_KEY_ID, $keyId) || $key === false
            || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new RuntimeException('The audit archive key is unavailable.');
        }

        return $key;
    }
}
