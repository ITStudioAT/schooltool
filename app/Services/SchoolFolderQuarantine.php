<?php

namespace App\Services;

use App\Models\School;
use Closure;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class SchoolFolderQuarantine
{
    private const Root = '.school-folder-quarantine';

    /**
     * @return array{orphans: list<string>, quarantined: list<string>, retained: list<string>, restored: list<string>, failed: list<string>}
     */
    public function scan(bool $apply): array
    {
        $disk = Storage::disk('local');
        if (! $apply) {
            return $this->scanDisk($disk, false);
        }

        return $this->withLock($disk, fn () => $this->scanDisk($disk, true));
    }

    public function restore(string $path): bool
    {
        if ($this->schoolId($path) === null) {
            return false;
        }

        $disk = Storage::disk('local');

        return $this->withLock($disk, fn () => $this->restorePath($disk, $path));
    }

    public function restoreProblem(string $path): ?string
    {
        $disk = Storage::disk('local');
        if ($this->schoolId($path) === null || ! $this->isRealDirectory($disk, $this->retainedKey($path))) {
            return 'Restore requires an exact retained relative path.';
        }

        for ($parent = dirname($path); $parent !== '.'; $parent = dirname($parent)) {
            $absolute = $disk->path($parent);
            clearstatcache(true, $absolute);
            if (is_link($absolute) || (file_exists($absolute) && ! $this->isRealDirectory($disk, $parent))) {
                return 'The original parent folder is unavailable. The retained copy was preserved.';
            }
        }

        $destination = $disk->path($path);
        clearstatcache(true, $destination);

        return file_exists($destination) || is_link($destination)
            ? 'The original location is occupied. The active and retained copies were both preserved.'
            : null;
    }

    private function scanDisk(FilesystemAdapter $disk, bool $apply): array
    {
        $schools = School::withTrashed()->useWritePdo()->pluck('id')->all();
        $knownSchoolIds = array_fill_keys($schools, true);
        $retained = $this->schoolPaths($disk, self::Root.'/retained');
        $orphans = array_values(array_filter($this->schoolPaths($disk), fn ($path) => ! isset($knownSchoolIds[$this->schoolId($path)])));
        $summary = ['orphans' => $orphans, 'quarantined' => [], 'retained' => $retained, 'restored' => [], 'failed' => []];
        if (! $apply) {
            return $summary;
        }
        if ($schools === []) {
            throw new RuntimeException('The schools table is empty. Private school folders were left in place.');
        }

        foreach ($retained as $path) {
            if ($this->schoolExists($path)) {
                $summary[$this->restorePath($disk, $path) ? 'restored' : 'failed'][] = $path;
            }
        }

        foreach ($orphans as $path) {
            if (! $this->readyToQuarantine($disk, $path)) {
                continue;
            }
            if ($this->schoolExists($path)) {
                $disk->delete($this->pendingKey($path));

                continue;
            }

            if (! $this->moveDirectory($disk, $path, $this->retainedKey($path))) {
                $summary['failed'][] = $path;

                continue;
            }
            $disk->delete($this->pendingKey($path));
            if ($this->schoolExists($path)) {
                $summary[$this->restorePath($disk, $path) ? 'restored' : 'failed'][] = $path;
            } else {
                $summary['quarantined'][] = $path;
            }
        }

        foreach ($disk->allFiles(self::Root.'/pending') as $marker) {
            $path = substr($marker, strlen(self::Root.'/pending/'), -5);
            if (str_ends_with($marker, '.json') && $this->schoolId($path) !== null && ! in_array($path, $orphans, true)) {
                $disk->delete($marker);
            }
        }
        $summary['retained'] = $this->schoolPaths($disk, self::Root.'/retained');

        return $summary;
    }

    private function readyToQuarantine(FilesystemAdapter $disk, string $path): bool
    {
        clearstatcache(true, $disk->path($path));
        $stats = @lstat($disk->path($path));
        if ($stats === false || ! $this->isRealDirectory($disk, $path)) {
            return false;
        }

        $key = $this->pendingKey($path);
        if (! $this->ensureDirectory($disk, dirname($key)) || is_link($disk->path($key))) {
            throw new RuntimeException('The orphan observation path is unavailable.');
        }
        $marker = $disk->fileExists($key) ? json_decode($disk->get($key) ?? '', true) : null;
        $signature = [$stats['dev'], $stats['ino'], $stats['ctime'], $stats['mtime']];
        $now = now()->timestamp;
        if (($marker['signature'] ?? null) === $signature && is_int($marker['seen_at'] ?? null) && $marker['seen_at'] <= $now) {
            return $marker['seen_at'] <= $now - 86400;
        }

        if (! $disk->put($key, json_encode(['signature' => $signature, 'seen_at' => $now], JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('The orphan observation could not be recorded.');
        }

        return false;
    }

    /** @return list<string> */
    private function schoolPaths(FilesystemAdapter $disk, string $prefix = ''): array
    {
        $paths = [];
        foreach (['', 'materials/schools', 'materials/temp'] as $root) {
            $directory = trim($prefix.'/'.$root, '/');
            foreach ($disk->directories($directory) as $entry) {
                $path = $prefix === '' ? $entry : substr($entry, strlen($prefix) + 1);
                if ($this->schoolId($path) !== null) {
                    $paths[] = $path;
                }
            }
        }
        sort($paths, SORT_STRING);

        return $paths;
    }

    private function schoolExists(string $path): bool
    {
        return School::withTrashed()->useWritePdo()->where('id', $this->schoolId($path))->exists();
    }

    private function schoolId(string $path): ?string
    {
        return preg_match('~\A(?:materials/(?:schools|temp)/)?([1-9][0-9]{0,18})\z~', $path, $parts) === 1 ? $parts[1] : null;
    }

    private function restorePath(FilesystemAdapter $disk, string $path): bool
    {
        if (! $this->moveDirectory($disk, $this->retainedKey($path), $path)) {
            return false;
        }
        $disk->delete($this->pendingKey($path));

        return true;
    }

    private function moveDirectory(FilesystemAdapter $disk, string $from, string $to): bool
    {
        $parent = dirname($to);
        if (! $this->isRealDirectory($disk, $from) || ! $this->ensureDirectory($disk, $parent === '.' ? '' : $parent)) {
            return false;
        }

        $destination = $disk->path($to);
        clearstatcache(true, $destination);
        if (file_exists($destination) || is_link($destination)) {
            return false;
        }

        return @rename($disk->path($from), $destination);
    }

    private function ensureDirectory(FilesystemAdapter $disk, string $path): bool
    {
        $current = '';
        foreach ($path === '' ? [] : explode('/', $path) as $segment) {
            $current = ltrim($current.'/'.$segment, '/');
            if (! $disk->directoryExists($current) && ! $disk->makeDirectory($current)) {
                return false;
            }
            if (! $this->isRealDirectory($disk, $current)) {
                return false;
            }
        }

        return $this->isRealDirectory($disk, $current);
    }

    private function isRealDirectory(FilesystemAdapter $disk, string $path): bool
    {
        $root = realpath($disk->path(''));
        $absolute = $disk->path($path);
        $actual = realpath($absolute);
        if ($root === false || $actual === false || ! is_dir($actual)) {
            return false;
        }

        $expected = rtrim(str_replace('\\', '/', $root), '/').($path === '' ? '' : '/'.$path);
        $normalized = str_replace('\\', '/', $actual);

        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($expected, $normalized) === 0 : $expected === $normalized;
    }

    private function pendingKey(string $path): string
    {
        return self::Root.'/pending/'.$path.'.json';
    }

    private function retainedKey(string $path): string
    {
        return self::Root.'/retained/'.$path;
    }

    private function withLock(FilesystemAdapter $disk, Closure $operation): mixed
    {
        if (! $this->ensureDirectory($disk, self::Root)) {
            throw new RuntimeException('The private quarantine directory is unavailable.');
        }
        $lockPath = $disk->path(self::Root.'/.lock');
        if (is_link($lockPath)) {
            throw new RuntimeException('The private quarantine directory must be on the local filesystem.');
        }

        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('The private quarantine could not be locked.');
        }
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Another private quarantine operation is running.');
            }

            return $operation();
        } finally {
            fclose($lock);
        }
    }
}
