<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use JsonException;
use Throwable;

class RetirePlaceholderPasswords extends Command
{
    protected $signature = 'users:retire-placeholder-passwords
        {manifest : Local JSON containing school_id and verified accounts (user_id, password_hash_sha256)}
        {--apply : Remove the verified current placeholder hashes}
        {--expected= : Digest returned by the dry run}';

    protected $description = 'Dry-run or retire independently verified legacy placeholder credentials in one school';

    protected $help = 'Use a reviewed manifest for one school. Each password_hash_sha256 must be the SHA-256 of the stored hash that was independently confirmed as a placeholder credential. The default dry run reports counts and a digest. Apply only with that digest via --expected.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $expected = $this->option('expected');
        if ($apply ? ! $this->isDigest($expected) : $expected !== null) {
            $this->error('Zum Anwenden ist der Prüfwert aus dem Dry Run erforderlich.');

            return self::FAILURE;
        }

        $manifest = $this->readManifest((string) $this->argument('manifest'));
        if ($manifest === null) {
            $this->error('Die Prüfliste fehlt oder ist ungültig.');

            return self::FAILURE;
        }

        try {
            $report = $apply
                ? DB::transaction(fn (): ?array => $this->inspect($manifest, $expected), 3)
                : $this->inspect($manifest);
        } catch (Throwable) {
            $this->error('Die Kennwortprüfung konnte nicht abgeschlossen werden.');

            return self::FAILURE;
        }

        if ($report === null) {
            $this->error('Der Prüfstand hat sich geändert. Bitte den Dry Run erneut ausführen.');

            return self::FAILURE;
        }

        $this->line(json_encode($report, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    /** @return array{school_id: int, accounts: array<int, string>}|null */
    private function readManifest(string $file): ?array
    {
        $path = realpath($file);
        if ($path === false || ! is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);
        if ($contents === false) {
            return null;
        }

        try {
            $data = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        $schoolId = $data['school_id'] ?? null;
        $rows = $data['accounts'] ?? null;
        if (! is_int($schoolId) || $schoolId < 1 || ! is_array($rows) || ! array_is_list($rows) || $rows === []) {
            return null;
        }

        $accounts = [];
        foreach ($rows as $row) {
            $id = $row['user_id'] ?? null;
            $digest = $row['password_hash_sha256'] ?? null;
            if (! is_int($id) || $id < 1 || isset($accounts[$id]) || ! $this->isDigest($digest)) {
                return null;
            }

            $accounts[$id] = $digest;
        }

        ksort($accounts, SORT_NUMERIC);

        return ['school_id' => $schoolId, 'accounts' => $accounts];
    }

    /**
     * @param  array{school_id: int, accounts: array<int, string>}  $manifest
     * @return array{digest: string, matched: int, already_without_password: int, unconfirmed: int, retired: int}|null
     */
    private function inspect(array $manifest, ?string $expected = null): ?array
    {
        $query = DB::table('users')->where('school_id', $manifest['school_id']);
        $candidates = (clone $query)->whereIntegerInRaw('id', array_keys($manifest['accounts']))->orderBy('id');
        $users = ($expected === null ? $candidates : $candidates->lockForUpdate())->get(['id', 'password']);

        $matched = [];
        $withoutPassword = [];
        foreach ($users as $user) {
            if ($user->password === null) {
                $withoutPassword[] = (int) $user->id;
            } elseif (hash_equals($manifest['accounts'][$user->id], hash('sha256', $user->password))) {
                $matched[] = (int) $user->id;
            }
        }

        $digest = hash('sha256', json_encode([DB::connection()->getDatabaseName(), $manifest, $matched, $withoutPassword], JSON_THROW_ON_ERROR));
        if ($expected !== null && ! hash_equals($expected, $digest)) {
            return null;
        }

        $retired = $expected !== null && $matched !== []
            ? $query->whereIntegerInRaw('id', $matched)->update(['password' => null])
            : 0;

        return [
            'digest' => $digest,
            'matched' => count($matched),
            'already_without_password' => count($withoutPassword),
            'unconfirmed' => count($manifest['accounts']) - count($matched) - count($withoutPassword),
            'retired' => $retired,
        ];
    }

    private function isDigest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }
}
