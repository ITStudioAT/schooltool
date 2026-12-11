<?php

namespace App\Services;

use App\Models\Import116Run;
use App\Models\School;
use App\Support\PrivateImportSourceFile;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

final class Import116SourceQuarantine
{
    /** Call under the school lock used for Import 116 history mutations. */
    public function retainAfterHistoryDeletion(Import116Run $run): array
    {
        $schoolId = (int) $run->school_id;
        $schoolyearId = (int) $run->schoolyear_id;
        if ($run->source_path === null) {
            return ['state' => 'none'];
        }
        if (min($schoolId, $schoolyearId, $run->id) < 1) {
            return ['state' => 'unavailable'];
        }

        $directory = $this->sourceDirectory($schoolId, $schoolyearId);
        $resolved = PrivateImportSourceFile::resolve($run->source_path, $directory);
        if ($resolved === null) {
            return ['state' => 'unavailable'];
        }

        $original = $directory.'/'.basename($resolved);
        $source = $this->safePath($original);
        abort_unless($source !== null && $this->samePath($resolved, $source)
            && ! is_link(storage_path($run->source_path)) && $this->isRegularFile($source), 409,
            'Die Quelldatei konnte nicht sicher zugeordnet werden.');

        $references = Import116Run::query()->where('school_id', $schoolId)
            ->whereKeyNot($run->id)->whereNotNull('source_path')->select(['id', 'source_path'])
            ->lockForUpdate()->lazyById();
        foreach ($references as $reference) {
            $candidate = PrivateImportSourceFile::resolve($reference->source_path, $directory);
            if ($candidate !== null && $this->samePath($candidate, $source)) {
                return ['state' => 'referenced'];
            }
        }

        $extension = $this->fileExtension($original);
        $sha256 = hash_file('sha256', $source);
        abort_unless($extension !== null && is_string($sha256), 409, 'Die Quelldatei konnte nicht geprüft werden.');

        $vault = $this->quarantineDirectory($schoolId, $schoolyearId, $run->id);
        $destination = $this->safePath("$vault/source.$extension", createDirectories: true);
        $manifest = $this->safePath("$vault/manifest.encrypted");
        abort_unless($manifest !== null && $destination !== null && $this->vacant($manifest) && $this->vacant($destination),
            409, 'Die Quelldatei konnte nicht sicher abgelegt werden.');

        $payload = [
            'scope' => [$schoolId, $schoolyearId, $run->id],
            'original' => $original,
            'sha256' => $sha256,
            'purge_after' => $this->newRetentionDeadline(),
        ];
        $encoded = Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR));
        if (file_put_contents($manifest, $encoded, LOCK_EX) !== strlen($encoded)) {
            @unlink($manifest);
            throw new RuntimeException('Die Quarantäne-Zuordnung konnte nicht gespeichert werden.');
        }
        if (! @rename($source, $destination)) {
            @unlink($manifest);
            throw new RuntimeException('Die Quelldatei konnte nicht in Quarantäne verschoben werden.');
        }
        if (! $this->matchesChecksum($destination, $sha256)) {
            if ($this->vacant($source) && @rename($destination, $source)) {
                @unlink($manifest);
            }
            throw new RuntimeException('Die Quelldatei konnte in Quarantäne nicht verifiziert werden.');
        }

        return ['state' => 'quarantined', 'sha256' => $sha256];
    }

    public function restore(int $schoolId, int $schoolyearId, int $runId): bool
    {
        if (min($schoolId, $schoolyearId, $runId) < 1) {
            return false;
        }

        return DB::transaction(function () use ($schoolId, $schoolyearId, $runId): bool {
            School::withTrashed()->lockForUpdate()->findOrFail($schoolId);
            $vault = $this->quarantineDirectory($schoolId, $schoolyearId, $runId);
            $manifest = $this->safePath("$vault/manifest.encrypted");
            $data = $this->readManifest($manifest, $schoolId, $schoolyearId, $runId);
            if ($data === null || ($data['purging'] ?? false)) {
                return false;
            }

            $original = $data['original'];
            $checksum = $data['sha256'];
            $extension = $this->fileExtension($original);
            $file = $this->safePath("$vault/source.$extension");
            $destination = $this->safePath($original, createDirectories: true);
            if ($file === null || $destination === null || ! $this->vacant($destination) || ! $this->matchesChecksum($file, $checksum)
                || ! @rename($file, $destination)) {
                return false;
            }
            if (! $this->matchesChecksum($destination, $checksum)) {
                if ($this->vacant($file)) {
                    @rename($destination, $file);
                }

                return false;
            }

            @unlink($manifest);
            @rmdir(dirname($manifest));

            return true;
        });
    }

    /** @return iterable<array{school_id: int, schoolyear_id: int, run_id: int, status: string, purge_after: ?int}> */
    public function maintain(bool $apply = false, ?int $onlySchool = null): iterable
    {
        if ($onlySchool !== null && $onlySchool < 1) {
            return;
        }
        $schools = $onlySchool === null ? $this->scopedDirectories('app/private') : [$onlySchool];
        foreach ($schools as $schoolId) {
            $root = "app/private/$schoolId/.import116-source-quarantine";
            foreach ($this->scopedDirectories($root) as $schoolyearId) {
                foreach ($this->scopedDirectories("$root/$schoolyearId") as $runId) {
                    $entry = DB::transaction(fn (): array => $this->maintainEntry($schoolId, $schoolyearId, $runId, $apply));
                    if ($entry['status'] !== 'empty') {
                        yield ['school_id' => $schoolId, 'schoolyear_id' => $schoolyearId, 'run_id' => $runId, ...$entry];
                    }
                }
            }
        }
    }

    /** @return array{status: string, purge_after: ?int} */
    private function maintainEntry(int $schoolId, int $schoolyearId, int $runId, bool $apply): array
    {
        $school = School::withTrashed()->lockForUpdate()->find($schoolId);
        $vault = $this->quarantineDirectory($schoolId, $schoolyearId, $runId);
        $manifest = $this->safePath("$vault/manifest.encrypted");
        if ($manifest === null) {
            return ['status' => 'review', 'purge_after' => null];
        }
        if ($this->vacant($manifest)) {
            foreach (['xlsx', 'xls'] as $extension) {
                $unverified = $this->safePath("$vault/source.$extension");
                if ($unverified !== null && ! $this->vacant($unverified)) {
                    return ['status' => 'review', 'purge_after' => null];
                }
            }

            return ['status' => 'empty', 'purge_after' => null];
        }
        $data = $this->readManifest($manifest, $schoolId, $schoolyearId, $runId);
        if ($school === null || $data === null) {
            return ['status' => 'review', 'purge_after' => null];
        }
        $deadline = $data['purge_after'] ?? null;
        if ($deadline !== null && $deadline > now()->getTimestamp()) {
            return ['status' => 'retained', 'purge_after' => $deadline];
        }

        $extension = $this->fileExtension($data['original']);
        $sourceRelative = "$vault/source.$extension";
        $source = $this->safePath($sourceRelative);
        if ($this->hasLiveReference($schoolId, $runId, $data['original'], $sourceRelative)) {
            return ['status' => 'referenced', 'purge_after' => $deadline];
        }
        if ($source === null || (! $this->matchesChecksum($source, $data['sha256'])
                && ! (($data['purging'] ?? false) && $this->vacant($source)))) {
            return ['status' => 'review', 'purge_after' => $deadline];
        }
        if ($deadline === null) {
            if (! $apply) {
                return ['status' => 'legacy', 'purge_after' => null];
            }
            $data['purge_after'] = $this->newRetentionDeadline();
            if (! $this->replaceManifest($manifest, $data)) {
                return ['status' => 'review', 'purge_after' => null];
            }

            return ['status' => 'enrolled', 'purge_after' => $data['purge_after']];
        }
        if (! $apply) {
            return ['status' => 'eligible', 'purge_after' => $deadline];
        }

        if (! ($data['purging'] ?? false)) {
            $data['purging'] = true;
            if (! $this->replaceManifest($manifest, $data)) {
                return ['status' => 'review', 'purge_after' => $deadline];
            }
        }
        if ((! $this->vacant($source) && ! @unlink($source)) || ! @unlink($manifest)) {
            return ['status' => 'review', 'purge_after' => $deadline];
        }
        @rmdir(dirname($manifest));

        return ['status' => 'purged', 'purge_after' => $deadline];
    }

    private function hasLiveReference(int $schoolId, int $runId, string $original, string $sourceRelative): bool
    {
        $runs = Import116Run::query()->where('school_id', $schoolId)->select(['id', 'source_path'])->lockForUpdate()->lazyById();
        $vault = dirname($sourceRelative);
        $source = PrivateImportSourceFile::resolve($sourceRelative, $vault);
        foreach ($runs as $run) {
            if ((int) $run->id === $runId) {
                return true;
            }
            $path = str_replace('\\', '/', trim((string) $run->source_path));
            if ($this->samePath($path, $original) || $this->samePath($path, $sourceRelative)) {
                return true;
            }
            if ($source !== null) {
                $reference = PrivateImportSourceFile::resolve($run->source_path, $vault);
                if ($reference !== null && $this->samePath($reference, $source)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function readManifest(?string $path, int $schoolId, int $schoolyearId, int $runId): ?array
    {
        if ($path === null || ! $this->isRegularFile($path)) {
            return null;
        }
        $encoded = @file_get_contents($path, length: 16_384);
        if (! is_string($encoded)) {
            return null;
        }
        try {
            $data = json_decode(Crypt::decryptString($encoded), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }
        if (($data['scope'] ?? null) !== [$schoolId, $schoolyearId, $runId]
            || ! is_string($data['original'] ?? null) || dirname($data['original']) !== $this->sourceDirectory($schoolId, $schoolyearId)
            || $this->fileExtension($data['original']) === null
            || ! is_string($data['sha256'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $data['sha256']) !== 1
            || (array_key_exists('purge_after', $data) && (! is_int($data['purge_after']) || $data['purge_after'] < 1))
            || (array_key_exists('purging', $data) && ($data['purging'] !== true || ! isset($data['purge_after'])))) {
            return null;
        }

        return $data;
    }

    private function replaceManifest(string $path, array $data): bool
    {
        $pending = dirname($path).DIRECTORY_SEPARATOR.'.manifest-'.Str::uuid().'.tmp';
        $encoded = Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR));
        if (@file_put_contents($pending, $encoded, LOCK_EX) !== strlen($encoded) || ! @rename($pending, $path)) {
            @unlink($pending);

            return false;
        }

        return true;
    }

    /** @return iterable<int> */
    private function scopedDirectories(string $directory): iterable
    {
        $placeholder = $this->safePath("$directory/.scope");
        if ($placeholder === null) {
            return;
        }
        $path = dirname($placeholder);
        foreach (@scandir($path) ?: [] as $entry) {
            $id = filter_var($entry, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $candidate = $path.DIRECTORY_SEPARATOR.$entry;
            if ($id !== false && (string) $id === $entry && ! is_link($candidate) && is_dir($candidate)) {
                yield $id;
            }
        }
    }

    private function newRetentionDeadline(): int
    {
        return now()->addDays(max(1, (int) config('schooltool.import116_quarantine_retention_days', 90)))->getTimestamp();
    }

    private function sourceDirectory(int $schoolId, int $schoolyearId): string
    {
        return "app/private/$schoolId/import116-sources/$schoolyearId";
    }

    private function quarantineDirectory(int $schoolId, int $schoolyearId, int $runId): string
    {
        return "app/private/$schoolId/.import116-source-quarantine/$schoolyearId/$runId";
    }

    private function fileExtension(string $path): ?string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return in_array($extension, ['xlsx', 'xls'], true) ? $extension : null;
    }

    private function safePath(string $relative, bool $createDirectories = false): ?string
    {
        $segments = explode('/', $relative);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || strpbrk($segment, "\\:\0") !== false) {
                return null;
            }
        }

        $root = realpath(storage_path());
        if ($root === false) {
            return null;
        }
        $name = array_pop($segments);
        $directory = $root;
        foreach ($segments as $segment) {
            $directory .= DIRECTORY_SEPARATOR.$segment;
            if ($createDirectories && ! is_dir($directory) && ! is_link($directory)) {
                @mkdir($directory, 0700);
            }
            $actual = realpath($directory);
            if ($actual === false || ! is_dir($actual) || ! $this->samePath($actual, $directory)) {
                return null;
            }
        }

        return $directory.DIRECTORY_SEPARATOR.$name;
    }

    private function samePath(string $left, string $right): bool
    {
        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($left, $right) === 0 : $left === $right;
    }

    private function isRegularFile(string $path): bool
    {
        clearstatcache(true, $path);

        return ! is_link($path) && is_file($path);
    }

    private function vacant(string $path): bool
    {
        clearstatcache(true, $path);

        return ! is_link($path) && ! file_exists($path);
    }

    private function matchesChecksum(string $path, string $expected): bool
    {
        $hash = $this->isRegularFile($path) ? @hash_file('sha256', $path) : false;

        return is_string($hash) && hash_equals($expected, $hash);
    }
}
