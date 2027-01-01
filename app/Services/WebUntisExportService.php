<?php

namespace App\Services;

use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class WebUntisExportService
{
    private const MAX_CSV_BYTES = 10 * 1024 * 1024;

    private const ARCHIVE_UNCONFIRMED_EXIT_CODE = 20;

    public function allows(int $userId, int $schoolId, string $email): bool
    {
        $directory = $this->installationDirectory();
        $binding = $directory === null ? false : @file_get_contents($directory.'/account.sha256', length: 128);

        return $userId > 0 && $schoolId > 0 && $email !== '' && is_string($binding)
            && hash_equals(trim($binding), hash('sha256', "schooltool-local-webuntis-v1\n{$userId}\n{$schoolId}\n{$email}"));
    }

    /** @return array{csv: string, archived: bool} */
    public function run(): array
    {
        $directory = $this->installationDirectory();
        abort_if($directory === null, 503);

        $lock = @fopen($directory.'/export.lock', 'c');
        abort_if($lock === false, 503);

        try {
            abort_unless(flock($lock, LOCK_EX | LOCK_NB), 409);

            $script = base_path('scripts/run-local-webuntis.ps1');
            $powerShell = $this->powerShellExecutable();
            abort_unless(is_file($script) && $powerShell !== null, 503);

            return $this->runInPrivateDirectory($directory, $powerShell, $script);
        } finally {
            fclose($lock);
        }
    }

    protected function installationDirectory(): ?string
    {
        $localAppData = getenv('LOCALAPPDATA');

        return PHP_OS_FAMILY === 'Windows' && is_string($localAppData)
            ? $localAppData.'/Schooltool/WebUntis'
            : null;
    }

    private function powerShellExecutable(): ?string
    {
        foreach (['ProgramFiles', 'ProgramW6432', 'ProgramFiles(x86)'] as $name) {
            $programFiles = getenv($name);
            if (is_string($programFiles) && is_file($executable = $programFiles.'/PowerShell/7/pwsh.exe')) {
                return $executable;
            }
        }

        return null;
    }

    /** @return array{csv: string, archived: bool} */
    private function runInPrivateDirectory(string $directory, string $powerShell, string $script): array
    {
        $work = $directory.'/run-'.Str::uuid();
        abort_unless(@mkdir($work, 0700), 503);

        $result = $work.'/report.csv';
        try {
            set_time_limit(165);
            $process = new Process(
                [$powerShell, '-NoProfile', '-NonInteractive', '-File', $script, '-OutputFile', $result],
                $directory,
                $this->environmentOverrides(),
                timeout: 155,
            );
            $process->disableOutput();
            try {
                $exitCode = $process->run();
            } catch (ProcessTimedOutException) {
                abort(504);
            }

            $parent = realpath($work);
            $resolved = realpath($result);
            abort_unless(
                in_array($exitCode, [0, self::ARCHIVE_UNCONFIRMED_EXIT_CODE], true)
                && $parent !== false && $resolved === $parent.DIRECTORY_SEPARATOR.'report.csv'
                && is_file($result) && ! is_link($result),
                502,
            );
            $csv = @file_get_contents($result, length: self::MAX_CSV_BYTES + 1);
            abort_unless(is_string($csv) && $csv !== '' && strlen($csv) <= self::MAX_CSV_BYTES, 502);

            return ['csv' => $csv, 'archived' => $exitCode === 0];
        } finally {
            if (is_file($result) || is_link($result)) {
                @unlink($result);
            }
            @rmdir($work);
        }
    }

    /**
     * @return array<string, string|false>
     */
    private function environmentOverrides(): array
    {
        $needed = [
            'ALLUSERSPROFILE', 'APPDATA', 'COMMONPROGRAMFILES', 'COMSPEC', 'HOMEDRIVE', 'HOMEPATH',
            'LOCALAPPDATA', 'OS', 'PATH', 'PATHEXT', 'PROGRAMDATA', 'PROGRAMFILES', 'PROGRAMFILES(X86)',
            'PROGRAMW6432', 'SYSTEMDRIVE', 'SYSTEMROOT', 'TEMP', 'TMP', 'USERDOMAIN', 'USERNAME',
            'USERPROFILE', 'WINDIR',
        ];
        $keys = array_keys(array_merge($_SERVER, $_ENV, getenv()));

        $environment = array_fill_keys(
            array_filter($keys, fn (string $key): bool => ! in_array(strtoupper($key), $needed, true)),
            false,
        );
        foreach ($needed as $name) {
            $value = getenv($name);
            if ($value !== false) {
                $environment[$name] = $value;
            }
        }

        return $environment;
    }
}
