<?php

namespace App\Support;

use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use ZipArchive;

final class PrivateImportSourceFile
{
    public static function resolve(?string $relativePath, string $expectedRelativeDirectory): ?string
    {
        if (! is_string($relativePath) || trim($relativePath) === '') {
            return null;
        }

        $normalizedPath = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, trim($relativePath));
        $normalizedDirectory = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, trim($expectedRelativeDirectory));
        $resolvedFile = realpath(storage_path($normalizedPath));
        $resolvedDirectory = realpath(storage_path($normalizedDirectory));

        if ($resolvedFile === false || $resolvedDirectory === false || ! is_file($resolvedFile)) {
            return null;
        }

        $directoryPrefix = rtrim($resolvedDirectory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        return str_starts_with($resolvedFile, $directoryPrefix) ? $resolvedFile : null;
    }

    public static function downloadName(?string $originalFilename, string $fallbackBaseName, string $extension): string
    {
        $normalizedFilename = str_replace('\\', '/', trim((string) $originalFilename));
        $baseName = pathinfo(basename($normalizedFilename), PATHINFO_FILENAME);
        $safeBaseName = Str::slug($baseName) ?: Str::slug($fallbackBaseName) ?: 'import';
        $safeExtension = preg_replace('/[^a-z0-9]/', '', Str::lower($extension)) ?: 'dat';

        return "{$safeBaseName}.{$safeExtension}";
    }

    public static function csvDelimiter(string $headerLine): string
    {
        $delimiters = [';' => substr_count($headerLine, ';'), ',' => substr_count($headerLine, ','), "\t" => substr_count($headerLine, "\t")];
        arsort($delimiters);

        return array_key_first($delimiters);
    }

    public static function csvDownload(string $source, string $originalName, bool $original): BinaryFileResponse
    {
        $temporary = tempnam(sys_get_temp_dir(), 'schooltool-csv-');
        if ($temporary === false) {
            throw new RuntimeException('Die Download-Datei konnte nicht vorbereitet werden.');
        }

        try {
            if ($original) {
                $archive = new ZipArchive;
                if ($archive->open($temporary, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
                    throw new RuntimeException('Das Archiv konnte nicht geöffnet werden.');
                }
                $added = $archive->addFile($source, $originalName);
                $closed = $archive->close();
                if (! $added || ! $closed) {
                    throw new RuntimeException('Die Originaldatei konnte nicht archiviert werden.');
                }

                return response()->download($temporary, self::downloadName($originalName, 'import', 'zip'), [
                    'Content-Type' => 'application/zip',
                    'Cache-Control' => 'private, no-store',
                ])->deleteFileAfterSend();
            }

            self::writeTextWorkbook($source, $temporary);

            return response()->download($temporary, self::downloadName($originalName, 'import', 'xlsx'), [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'private, no-store',
            ])->deleteFileAfterSend();
        } catch (Throwable $exception) {
            @unlink($temporary);

            throw $exception;
        }
    }

    private static function writeTextWorkbook(string $source, string $destination): void
    {
        $stream = fopen($source, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Die Originaldatei konnte nicht gelesen werden.');
        }
        try {
            if (fread($stream, 3) !== "\xEF\xBB\xBF") {
                rewind($stream);
            }
            $start = ftell($stream);
            $delimiter = self::csvDelimiter(fgets($stream) ?: '');
            fseek($stream, $start);
            $writer = new Writer;
            $writer->openToFile($destination);
            try {
                while (($row = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
                    $writer->addRow(new Row(array_map(static function (?string $value): StringCell {
                        $value ??= '';

                        return new StringCell(mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252'), null);
                    }, $row)));
                }
            } finally {
                $writer->close();
            }
        } finally {
            fclose($stream);
        }
    }
}
