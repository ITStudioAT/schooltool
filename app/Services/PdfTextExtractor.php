<?php

namespace App\Services;

use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

class PdfTextExtractor
{
    public const MAX_FILE_BYTES = 32 * 1024 * 1024;

    public const MAX_TEXT_BYTES = 1024 * 1024;

    public function extractFile(string $path): string
    {
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size < 1 || $size > self::MAX_FILE_BYTES) {
            throw new RuntimeException('Das PDF ist nicht lesbar oder überschreitet die zulässige Dateigröße.');
        }

        $php = (new PhpExecutableFinder)->find(false);
        if ($php === false) {
            throw new RuntimeException('Für die PDF-Textextraktion ist PHP CLI nicht verfügbar.');
        }

        $process = new Process([
            $php, '-d', 'memory_limit=256M', '-d', 'display_errors=0', '-d', 'log_errors=0',
            base_path('artisan'), 'schooltool:extract-pdf-text', '--no-ansi', '--no-interaction', '--', $path,
        ], base_path(), timeout: 20);
        try {
            if ($process->run() === 0) {
                return $process->getOutput();
            }
        } catch (ProcessTimedOutException $exception) {
            throw new RuntimeException('Die PDF-Textextraktion hat das Zeitlimit überschritten.', previous: $exception);
        }

        throw new RuntimeException('Die PDF-Textextraktion ist fehlgeschlagen oder hat das Speicherlimit überschritten.');
    }

    public function extractBytes(string $bytes): string
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_FILE_BYTES) {
            throw new RuntimeException('Das PDF ist leer oder überschreitet die zulässige Dateigröße.');
        }

        $path = tempnam(sys_get_temp_dir(), 'schooltool_pdf_');
        if ($path === false) {
            throw new RuntimeException('Das PDF konnte nicht zur Verarbeitung vorbereitet werden.');
        }

        try {
            if (file_put_contents($path, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Das PDF konnte nicht vollständig zur Verarbeitung vorbereitet werden.');
            }

            return $this->extractFile($path);
        } finally {
            @unlink($path);
        }
    }
}
