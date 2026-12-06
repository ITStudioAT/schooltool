<?php

namespace App\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Uid\Ulid;
use Throwable;

class OvhStorageTest
{
    public const DISK = 'ovh_test';

    public const PREFIX = 'schooltool-ovh-test/v1';

    public const MAX_BATCH_FILES = 120;

    public const MAX_BATCH_BYTES = 96 * 1024 * 1024;

    private const MAX_FILE_BYTES = 8 * 1024 * 1024;

    private function settings(): array
    {
        $config = config('filesystems.disks.'.self::DISK, []);
        $workstation = 'schooltool.ovh-test.workstation';
        if (blank($config['key'] ?? null) && blank($config['secret'] ?? null)
            && app()->environment('local') && app()->bound($workstation)) {
            return array_replace($config, app($workstation));
        }

        return $config;
    }

    public function configured(array $expected = []): bool
    {
        $config = $this->settings();
        foreach (['key', 'secret', 'region', 'bucket', 'endpoint'] as $setting) {
            if (! is_string($config[$setting] ?? null) || trim($config[$setting]) === '') {
                return false;
            }
        }
        foreach ($expected as $setting => $value) {
            if (($config[$setting] ?? null) !== $value) {
                return false;
            }
        }

        return parse_url($config['endpoint'], PHP_URL_SCHEME) === 'https'
            && filled(parse_url($config['endpoint'], PHP_URL_HOST));
    }

    public function disk(): FilesystemAdapter
    {
        $config = config('filesystems.disks.'.self::DISK, []);
        $settings = $this->settings();

        return $settings === $config ? Storage::disk(self::DISK) : Storage::build($settings);
    }

    public function maxFileBytes(): int
    {
        // Leave space for the multipart headers when PHP's POST limit is the tighter bound.
        $bytes = min(self::MAX_FILE_BYTES, max(0, UploadedFile::getMaxFilesize() - 16 * 1024));

        return intdiv((int) $bytes, 1024) * 1024;
    }

    public function runs(int $userId): array
    {
        $directories = $this->access(fn (FilesystemAdapter $disk): array => $disk->directories($this->ownerPrefix($userId)));
        $runs = [];
        foreach ($directories as $directory) {
            $id = Str::afterLast($directory, '/');
            if (Str::isUlid($id)) {
                $runs[] = ['id' => $id, 'started_at' => Ulid::fromString($id)->getDateTime()->format(DATE_ATOM)];
            }
        }

        return collect($runs)->sortByDesc('id')->values()->all();
    }

    public function files(int $userId, string $run): array
    {
        $prefix = $this->runPrefix($userId, $run);

        return $this->access(function (FilesystemAdapter $disk) use ($prefix): array {
            $files = [];
            foreach ($disk->getDriver()->listContents($prefix, true) as $entry) {
                if (! $entry->isFile() || ! str_starts_with($entry->path(), "{$prefix}/")) {
                    continue;
                }

                $storedPath = substr($entry->path(), strlen($prefix) + 1);
                $path = $this->originalPath($prefix, $storedPath);
                if ($path !== null) {
                    $files[] = $this->fileInfo($storedPath, $path, $entry->fileSize());
                }
            }

            return collect($files)->sortBy('path', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
        });
    }

    public function store(int $userId, string $run, string $path, UploadedFile $file): array
    {
        abort_unless(
            $this->validPath($path) && $this->parts($path)[1] === $file->getClientOriginalName(),
            422,
            'Der Datei- oder Ordnername kann nicht verwendet werden.',
        );

        $prefix = $this->runPrefix($userId, $run);
        [$directory, $name] = $this->parts($path);
        $storedName = 'st-'.$this->signature($prefix, $path).'--'.$name;
        $storedPath = $directory.$storedName;

        $this->access(function (FilesystemAdapter $disk) use ($prefix, $directory, $file, $storedName): void {
            $written = $disk->putFileAs(rtrim("{$prefix}/{$directory}", '/'), $file, $storedName, [
                'visibility' => 'private',
                'ContentType' => 'application/octet-stream',
            ]);
            if ($written === false) {
                throw new RuntimeException('Object write failed.');
            }
        });

        return $this->fileInfo($storedPath, $path, $file->getSize());
    }

    public function contents(int $userId, string $run, string $file): array
    {
        [$key, $path] = $this->resolveFile($userId, $run, $file);
        $contents = $this->access(static function (FilesystemAdapter $disk) use ($key): ?string {
            if (! $disk->fileExists($key)) {
                return null;
            }
            if ($disk->size($key) > self::MAX_FILE_BYTES) {
                throw new RuntimeException('Object exceeds the test limit.');
            }

            return $disk->get($key);
        });
        abort_if($contents === null, 404, 'Die Testdatei ist nicht mehr vorhanden.');

        return ['name' => $this->parts($path)[1], 'contents' => $contents];
    }

    public function delete(int $userId, string $run, string $file): void
    {
        [$key] = $this->resolveFile($userId, $run, $file);

        $this->access(static function (FilesystemAdapter $disk) use ($key): void {
            if (! $disk->delete($key)) {
                throw new RuntimeException('Object delete failed.');
            }
        });
    }

    private function resolveFile(int $userId, string $run, string $file): array
    {
        $prefix = $this->runPrefix($userId, $run);
        $storedPath = base64_decode(strtr($file, '-_', '+/'), true);
        $path = $storedPath === false ? null : $this->originalPath($prefix, $storedPath);
        abort_if($path === null, 404, 'Die Testdatei wurde nicht gefunden.');

        return ["{$prefix}/{$storedPath}", $path];
    }

    private function ownerPrefix(int $userId): string
    {
        return self::PREFIX.'/'.$userId;
    }

    private function runPrefix(int $userId, string $run): string
    {
        return $this->ownerPrefix($userId).'/'.strtoupper($run);
    }

    private function originalPath(string $prefix, string $storedPath): ?string
    {
        [$directory, $storedName] = $this->parts($storedPath);
        if (! preg_match('/\Ast-([a-f0-9]{32})--(.+)\z/uD', $storedName, $parts)) {
            return null;
        }

        $path = $directory.$parts[2];

        return $this->validPath($path) && hash_equals($this->signature($prefix, $path), $parts[1]) ? $path : null;
    }

    private function signature(string $prefix, string $path): string
    {
        // Authenticate the full location, so a marked name copied to another directory or run is not accepted.
        return substr(hash_hmac('sha256', "{$prefix}/{$path}", app('encrypter')->getKey()), 0, 32);
    }

    private function parts(string $path): array
    {
        $separator = strrpos($path, '/');

        return $separator === false ? ['', $path] : [substr($path, 0, $separator + 1), substr($path, $separator + 1)];
    }

    private function validPath(string $path): bool
    {
        if ($path === '' || strlen($path) > 720) {
            return false;
        }

        foreach (explode('/', $path) as $part) {
            if ($part === '' || strlen($part) > 200 || str_contains($part, '\\')
                || preg_match('/[<>:"|?*\p{C}]|[ .]\z/u', $part) !== 0
                || preg_match('/\A(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|\z)/i', $part)) {
                return false;
            }
        }

        return true;
    }

    private function fileInfo(string $storedPath, string $path, ?int $bytes): array
    {
        return [
            'id' => rtrim(strtr(base64_encode($storedPath), '+/', '-_'), '='),
            'path' => $path,
            'name' => $this->parts($path)[1],
            'bytes' => $bytes,
        ];
    }

    private function access(callable $operation): mixed
    {
        if (! $this->configured()) {
            abort(response()->json(['message' => 'Der OVH-Testzugang ist noch nicht konfiguriert.'], 503));
        }

        try {
            return $operation($this->disk());
        } catch (Throwable) {
            abort(response()->json([
                'message' => 'Der OVH-Testzugriff ist fehlgeschlagen. Prüfe Verbindung, Bucket und Berechtigungen.',
            ], 502));
        }
    }
}
