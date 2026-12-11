<?php

namespace App\Console\Commands;

use App\Services\PersonalTeachingBackupFileService;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class PersonalTeachingBackupFileRekeyCommand extends Command
{
    private const MAX_BYTES = 100 * 1024 * 1024;

    protected $signature = 'teaching:personal-backup-rekey-file
        {school : Expected school ID}
        {user : Expected user ID}
        {file : Path to one local backup file}
        {--output= : Write the authenticated replacement to this new .schooltool file}
        {--verify-only : Verify that the file can be read using only a dedicated backup key}
        {--prompt-old-key : Read the historical application key once without echoing it}';

    protected $description = 'Locally rekey or verify one encrypted personal teaching backup file';

    public function handle(PersonalTeachingBackupFileService $files): int
    {
        $schoolId = filter_var($this->argument('school'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $userId = filter_var($this->argument('user'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $output = $this->option('output');
        $verifyOnly = (bool) $this->option('verify-only');
        $prompt = (bool) $this->option('prompt-old-key');
        if (! app()->environment(['local', 'testing']) || $schoolId === false || $userId === false
            || $verifyOnly === ($output !== null) || ($prompt && ($verifyOnly || ! $this->input->isInteractive()))) {
            $this->error('Geben Sie lokal Schule, Konto und entweder ein neues Ausgabeziel oder --verify-only an. Die verdeckte Schlüsseleingabe benötigt eine interaktive Konsole.');

            return self::INVALID;
        }

        $key = null;
        try {
            $contents = $this->readBackup((string) $this->argument('file'));
            if ($verifyOnly) {
                $files->verifyPortableFile($schoolId, $userId, $contents);
                $this->info('Diese Datei wurde unabhängig vom Anwendungsschlüssel geprüft.');

                return self::SUCCESS;
            }
            if ($prompt) {
                $key = $this->secret('Historischen Anwendungsschlüssel verdeckt eingeben', false);
                if (! is_string($key) || $key === '') {
                    throw new RuntimeException('No historical key supplied.');
                }
            }

            $replacement = $files->rekeyLegacyPortableFile($schoolId, $userId, $contents, $key);
            $this->writeVerifiedCopy((string) $output, $replacement);
        } catch (Throwable) {
            $this->error('Die Datei konnte nicht authentifiziert, geprüft oder kopiert werden. Prüfen Sie Konto, Schlüssel, Dateigröße und das freie Ausgabeziel.');

            return self::FAILURE;
        } finally {
            if (is_string($key)) {
                sodium_memzero($key);
            }
        }

        $this->info('Die unabhängig verschlüsselte Kopie wurde geprüft und gespeichert. Die ursprüngliche Datei wurde nicht geändert.');

        return self::SUCCESS;
    }

    private function readBackup(string $path): string
    {
        $this->assertLocalPath($path);
        $resolved = realpath($path);
        if ($resolved === false || is_link($path) || ! is_file($resolved)) {
            throw new RuntimeException('The input must be a regular local file.');
        }
        $this->assertLocalPath($resolved);
        $contents = @file_get_contents($resolved, length: self::MAX_BYTES + 1);
        if (! is_string($contents) || $contents === '' || strlen($contents) > self::MAX_BYTES) {
            throw new RuntimeException('Invalid source backup size.');
        }

        return $contents;
    }

    private function writeVerifiedCopy(string $path, string $ciphertext): void
    {
        $this->assertLocalPath($path);
        $directory = realpath(dirname($path));
        $name = basename($path);
        if ($directory === false || ! is_dir($directory) || str_contains($name, ':')
            || ! str_ends_with($name, '.schooltool') || strlen($ciphertext) > self::MAX_BYTES) {
            throw new RuntimeException('Invalid destination.');
        }
        $this->assertLocalPath($directory);

        $destination = $directory.DIRECTORY_SEPARATOR.$name;
        if (file_exists($destination) || is_link($destination)) {
            throw new RuntimeException('The destination already exists.');
        }
        $temporary = @tempnam($directory, '.schooltool-rekey-');
        if ($temporary === false) {
            throw new RuntimeException('Could not stage the replacement.');
        }

        try {
            if (realpath(dirname($temporary)) !== $directory) {
                throw new RuntimeException('The staging file is not on the destination volume.');
            }
            $stream = @fopen($temporary, 'r+b');
            if ($stream === false) {
                throw new RuntimeException('Could not open the staging file.');
            }
            try {
                if (fwrite($stream, $ciphertext) !== strlen($ciphertext) || ! fflush($stream) || ! fsync($stream)) {
                    throw new RuntimeException('The staged file could not be written.');
                }
            } finally {
                fclose($stream);
            }
            if (! hash_equals($ciphertext, $this->readBackup($temporary)) || ! @link($temporary, $destination)) {
                throw new RuntimeException('The staged file could not be verified and published without replacing an existing file.');
            }
        } finally {
            @unlink($temporary);
        }
    }

    private function assertLocalPath(string $path): void
    {
        $normalized = str_replace('\\', '/', $path);
        if ($normalized === '' || str_starts_with($normalized, '//') || str_contains($normalized, '://') || str_contains($path, "\0")) {
            throw new RuntimeException('Use a regular local file path.');
        }
    }
}
