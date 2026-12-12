<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use UnexpectedValueException;

/** @implements CastsAttributes<array<string, mixed>|null, array<string, mixed>|null> */
class Import116HistorySnapshot implements CastsAttributes
{
    public const Columns = ['before_snapshot', 'after_snapshot'];

    private const EncryptionKey = 'schooltool_encrypted_import116_snapshot_v1';

    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        return self::decode($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return self::encode($value);
    }

    public static function encode(?array $snapshot): ?string
    {
        if ($snapshot === null) {
            return null;
        }

        return json_encode([
            self::EncryptionKey => app('encrypter')->encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR)),
        ], JSON_THROW_ON_ERROR);
    }

    public static function decode(array|string|null $value, ?Encrypter $encrypter = null): ?array
    {
        $snapshot = is_string($value) ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : $value;
        if (is_array($snapshot) && array_key_exists(self::EncryptionKey, $snapshot)) {
            $ciphertext = $snapshot[self::EncryptionKey];
            if (! is_string($ciphertext)) {
                throw new UnexpectedValueException('Invalid encrypted Import 116 snapshot.');
            }

            $snapshot = json_decode(($encrypter ?? app('encrypter'))->decryptString($ciphertext), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($snapshot)) {
                throw new UnexpectedValueException('Invalid encrypted Import 116 snapshot.');
            }
        }
        if ($snapshot !== null && ! is_array($snapshot)) {
            throw new UnexpectedValueException('Invalid Import 116 snapshot.');
        }

        return $snapshot;
    }

    public static function isEncrypted(string $value): bool
    {
        $snapshot = json_decode($value, true, flags: JSON_THROW_ON_ERROR);

        return is_array($snapshot) && array_key_exists(self::EncryptionKey, $snapshot);
    }

    /** Preserve portable JSON for the encrypted backup and protected synchronisation transport. */
    public static function portableRow(array $row, ?Encrypter $encrypter = null): array
    {
        foreach (self::Columns as $column) {
            if (isset($row[$column])) {
                $row[$column] = json_encode(self::decode($row[$column], $encrypter), JSON_THROW_ON_ERROR);
            }
        }

        return $row;
    }

    public static function encryptRow(array $row): array
    {
        foreach (self::Columns as $column) {
            if (isset($row[$column])) {
                $row[$column] = self::encode(self::decode($row[$column]));
            }
        }

        return $row;
    }
}
