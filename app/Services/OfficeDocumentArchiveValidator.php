<?php

namespace App\Services;

use ZipArchive;

class OfficeDocumentArchiveValidator
{
    private const MAX_ARCHIVE_ENTRIES = 2_000;

    private const MAX_ENTRY_UNCOMPRESSED_BYTES = 33_554_432;

    private const MAX_ARCHIVE_UNCOMPRESSED_BYTES = 67_108_864;

    private const MAX_XML_UNCOMPRESSED_BYTES = 8_388_608;

    private const MAX_COMPRESSION_RATIO = 100;

    private const ZIP_SIGNATURES = [
        "PK\x03\x04",
        "PK\x05\x06",
        "PK\x07\x08",
    ];

    /** @var array<string, list<string>> */
    private const REQUIRED_ENTRIES = [
        'docx' => ['[Content_Types].xml', 'word/document.xml'],
        'docm' => ['[Content_Types].xml', 'word/document.xml'],
        'dotx' => ['[Content_Types].xml', 'word/document.xml'],
        'dotm' => ['[Content_Types].xml', 'word/document.xml'],
        'pptx' => ['[Content_Types].xml', 'ppt/presentation.xml'],
        'pptm' => ['[Content_Types].xml', 'ppt/presentation.xml'],
        'potx' => ['[Content_Types].xml', 'ppt/presentation.xml'],
        'potm' => ['[Content_Types].xml', 'ppt/presentation.xml'],
        'xlsx' => ['[Content_Types].xml', 'xl/workbook.xml'],
        'xlsm' => ['[Content_Types].xml', 'xl/workbook.xml'],
        'xltx' => ['[Content_Types].xml', 'xl/workbook.xml'],
        'xltm' => ['[Content_Types].xml', 'xl/workbook.xml'],
        'odt' => ['mimetype', 'content.xml'],
        'ott' => ['mimetype', 'content.xml'],
        'odp' => ['mimetype', 'content.xml'],
        'otp' => ['mimetype', 'content.xml'],
        'ods' => ['mimetype', 'content.xml'],
        'ots' => ['mimetype', 'content.xml'],
    ];

    /** @var array<string, string> */
    private const ODF_MIME_TYPES = [
        'odt' => 'application/vnd.oasis.opendocument.text',
        'ott' => 'application/vnd.oasis.opendocument.text-template',
        'odp' => 'application/vnd.oasis.opendocument.presentation',
        'otp' => 'application/vnd.oasis.opendocument.presentation-template',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'ots' => 'application/vnd.oasis.opendocument.spreadsheet-template',
    ];

    public function isSafe(string $path, string $extension): bool
    {
        if (! is_file($path) || ! is_readable($path)) {
            return false;
        }

        $extension = strtolower(ltrim(trim($extension), '.'));
        $expectsArchive = isset(self::REQUIRED_ENTRIES[$extension]);

        $archive = new ZipArchive;
        if ($archive->open($path, ZipArchive::CHECKCONS) !== true) {
            return ! $expectsArchive && ! $this->containsZipSignature($path);
        }

        if (! $expectsArchive) {
            $archive->close();

            return false;
        }

        try {
            $entrySizes = $this->validatedEntrySizes($archive);
            if ($entrySizes === null) {
                return false;
            }

            if (! $this->hasRequiredEntries($entrySizes, $extension)) {
                return false;
            }

            if (! $this->streamsMatchDeclaredSizes($archive, $entrySizes)) {
                return false;
            }

            return $this->hasExpectedOdfMimeType($archive, $entrySizes, $extension);
        } finally {
            $archive->close();
        }
    }

    private function containsZipSignature(string $path): bool
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return true;
        }

        $overlap = '';

        try {
            while (! feof($handle)) {
                $chunk = fread($handle, 65_536);
                if (! is_string($chunk) || ($chunk === '' && ! feof($handle))) {
                    return true;
                }

                $candidate = $overlap.$chunk;
                foreach (self::ZIP_SIGNATURES as $signature) {
                    if (str_contains($candidate, $signature)) {
                        return true;
                    }
                }

                $overlap = substr($candidate, -3);
            }
        } finally {
            fclose($handle);
        }

        return false;
    }

    /**
     * @return array<string, int>|null
     */
    private function validatedEntrySizes(ZipArchive $archive): ?array
    {
        if ($archive->numFiles < 1 || $archive->numFiles > self::MAX_ARCHIVE_ENTRIES) {
            return null;
        }

        $entrySizes = [];
        $caseInsensitiveNames = [];
        $uncompressedBytes = 0;
        $compressedBytes = 0;
        $xmlBytes = 0;

        for ($index = 0; $index < $archive->numFiles; $index++) {
            $statistics = $archive->statIndex($index);
            if (! is_array($statistics)) {
                return null;
            }

            $name = $statistics['name'] ?? null;
            $size = $statistics['size'] ?? null;
            $compressedSize = $statistics['comp_size'] ?? null;

            if (
                ! is_string($name)
                || ! is_int($size)
                || ! is_int($compressedSize)
                || ! $this->isSafeEntryName($name)
                || $size < 0
                || $compressedSize < 0
            ) {
                return null;
            }

            $caseInsensitiveName = strtolower($name);
            if (isset($caseInsensitiveNames[$caseInsensitiveName])) {
                return null;
            }

            if ($size > self::MAX_ENTRY_UNCOMPRESSED_BYTES) {
                return null;
            }

            if (
                $size > 0
                && (
                    $compressedSize === 0
                    || $size / $compressedSize > self::MAX_COMPRESSION_RATIO
                )
            ) {
                return null;
            }

            if ($size > self::MAX_ARCHIVE_UNCOMPRESSED_BYTES - $uncompressedBytes) {
                return null;
            }

            if ($compressedSize > PHP_INT_MAX - $compressedBytes) {
                return null;
            }

            $uncompressedBytes += $size;
            $compressedBytes += $compressedSize;

            if ($this->isXmlEntry($name)) {
                if ($size > self::MAX_XML_UNCOMPRESSED_BYTES - $xmlBytes) {
                    return null;
                }

                $xmlBytes += $size;
            }

            $entrySizes[$name] = $size;
            $caseInsensitiveNames[$caseInsensitiveName] = true;
        }

        if (
            $uncompressedBytes > 0
            && (
                $compressedBytes === 0
                || $uncompressedBytes / $compressedBytes > self::MAX_COMPRESSION_RATIO
            )
        ) {
            return null;
        }

        return $entrySizes;
    }

    private function isSafeEntryName(string $name): bool
    {
        if (
            $name === ''
            || str_contains($name, "\0")
            || str_contains($name, '\\')
            || str_starts_with($name, '/')
            || preg_match('/^[a-z]:/i', $name) === 1
        ) {
            return false;
        }

        $segments = explode('/', $name);
        $lastSegment = array_key_last($segments);

        foreach ($segments as $index => $segment) {
            if ($segment === '' && $index === $lastSegment && str_ends_with($name, '/')) {
                continue;
            }

            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    private function isXmlEntry(string $name): bool
    {
        $name = strtolower($name);

        return str_ends_with($name, '.xml') || str_ends_with($name, '.rels');
    }

    /**
     * @param  array<string, int>  $entrySizes
     */
    private function hasRequiredEntries(array $entrySizes, string $extension): bool
    {
        foreach (self::REQUIRED_ENTRIES[$extension] as $requiredEntry) {
            if (! array_key_exists($requiredEntry, $entrySizes)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, int>  $entrySizes
     */
    private function streamsMatchDeclaredSizes(ZipArchive $archive, array $entrySizes): bool
    {
        $totalBytes = 0;

        foreach ($entrySizes as $name => $declaredSize) {
            if (str_ends_with($name, '/')) {
                if ($declaredSize !== 0) {
                    return false;
                }

                continue;
            }

            $stream = $archive->getStream($name);
            if (! is_resource($stream)) {
                return false;
            }

            $entryBytes = 0;

            try {
                while (! feof($stream)) {
                    $chunk = @fread($stream, 8192);
                    if (! is_string($chunk) || ($chunk === '' && ! feof($stream))) {
                        return false;
                    }

                    $chunkBytes = strlen($chunk);
                    if ($chunkBytes > $declaredSize - $entryBytes) {
                        return false;
                    }

                    if ($chunkBytes > self::MAX_ARCHIVE_UNCOMPRESSED_BYTES - $totalBytes) {
                        return false;
                    }

                    $entryBytes += $chunkBytes;
                    $totalBytes += $chunkBytes;
                }
            } finally {
                fclose($stream);
            }

            if ($entryBytes !== $declaredSize) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, int>  $entrySizes
     */
    private function hasExpectedOdfMimeType(
        ZipArchive $archive,
        array $entrySizes,
        string $extension,
    ): bool {
        $expectedMimeType = self::ODF_MIME_TYPES[$extension] ?? null;
        if ($expectedMimeType === null) {
            return true;
        }

        if (($entrySizes['mimetype'] ?? PHP_INT_MAX) > 128) {
            return false;
        }

        $mimeType = $archive->getFromName('mimetype');

        return is_string($mimeType) && $mimeType === $expectedMimeType;
    }
}
