<?php

namespace App\Services;

use Generator;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class Import116SourceArchive
{
    private const CHUNK_SIZE = 256 * 1024;

    public function __construct(private readonly EncryptedRecordArchive $archives) {}

    public function isEncrypted(string $path): bool
    {
        return $this->archives->hasEnvelope($path);
    }

    public function seal(string $source, string $destination, ?string $original = null): void
    {
        $temporary = dirname($destination).DIRECTORY_SEPARATOR.'.import116-seal-'.Str::uuid();
        $key = $this->keyPair($this->encrypter()->getKey(), $original ?? $destination);
        try {
            $this->archives->write($temporary, EncryptedRecordArchive::publicKey($key), $this->chunks($source));
            if (! @rename($temporary, $destination)) {
                throw new RuntimeException('Die verschlüsselte Importdatei konnte nicht archiviert werden.');
            }
        } finally {
            sodium_memzero($key);
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /** Return the existing plaintext for legacy runs or an owned temporary copy. */
    public function materialize(string $path): string
    {
        if (! $this->isEncrypted($path)) {
            return $path;
        }

        $temporary = tempnam(sys_get_temp_dir(), 'schooltool-import116-');
        if ($temporary === false) {
            throw new RuntimeException('Die verschlüsselte Importdatei konnte nicht gelesen werden.');
        }
        foreach ($this->encrypter()->getAllKeys() as $masterKey) {
            $key = $this->keyPair($masterKey, $path);
            $stream = @fopen($temporary, 'wb');
            try {
                if ($stream === false) {
                    throw new RuntimeException;
                }
                foreach ($this->archives->read($path, $key) as $record) {
                    $bytes = isset($record['bytes']) && is_string($record['bytes']) ? base64_decode($record['bytes'], true) : false;
                    if ($bytes === false || strlen($bytes) > self::CHUNK_SIZE || fwrite($stream, $bytes) !== strlen($bytes)) {
                        throw new RuntimeException;
                    }
                }
                if (! fflush($stream)) {
                    throw new RuntimeException;
                }

                return $temporary;
            } catch (Throwable) {
                // Previous application keys can still decrypt retained archives.
            } finally {
                sodium_memzero($key);
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }
        @unlink($temporary);

        throw new RuntimeException('Die verschlüsselte Importdatei konnte nicht gelesen werden.');
    }

    private function chunks(string $source): Generator
    {
        $stream = @fopen($source, 'rb');
        if ($stream === false) {
            throw new RuntimeException;
        }

        try {
            while (! feof($stream)) {
                $bytes = fread($stream, self::CHUNK_SIZE);
                if ($bytes === false) {
                    throw new RuntimeException;
                }
                if ($bytes !== '') {
                    yield ['bytes' => base64_encode($bytes)];
                }
            }
        } finally {
            fclose($stream);
        }
    }

    private function encrypter(): Encrypter
    {
        return app('encrypter');
    }

    private function keyPair(#[\SensitiveParameter] string $key, string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        if (! preg_match('~(?:\A|/)(app/private/[1-9][0-9]*/import116-sources/[1-9][0-9]*/[^/]+)\z~', $normalized, $match)) {
            throw new RuntimeException('Die Archivdatei gehört keinem Import-116-Bestand an.');
        }

        return sodium_crypto_box_seed_keypair(hash_hkdf('sha256', $key, SODIUM_CRYPTO_BOX_SEEDBYTES,
            'schooltool-import116-source:'.$match[1]));
    }
}
