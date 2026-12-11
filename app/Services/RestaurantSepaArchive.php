<?php

namespace App\Services;

use App\Models\RestaurantSepaMandate;
use RuntimeException;
use SensitiveParameter;
use ZipArchive;

final class RestaurantSepaArchive
{
    public const FILENAME = 'SEPA-Mandat.zip';

    private const PDF_ENTRY = 'SEPA-Mandat.pdf';

    public function __construct(private readonly RestaurantSepaMandatePdfService $pdfs) {}

    /** @return array{archive: string, key: string, filename: string} */
    public function create(RestaurantSepaMandate $mandate): array
    {
        abort_unless(class_exists(ZipArchive::class) && ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256),
            503, 'Der verschlüsselte SEPA-Export ist derzeit nicht verfügbar.');

        $key = bin2hex(random_bytes(24));
        $pdf = $this->pdfs->createPdfContent($mandate);
        $temporary = tempnam(sys_get_temp_dir(), 'schooltool-sepa-');
        if ($temporary === false) {
            throw new RuntimeException('Der verschlüsselte SEPA-Export konnte nicht vorbereitet werden.');
        }

        try {
            $this->writeArchive($temporary, $pdf, $key);
            $this->verifyArchive($temporary, hash('sha256', $pdf), $key);
            $bytes = file_get_contents($temporary);
            if ($bytes === false) {
                throw new RuntimeException('Der verschlüsselte SEPA-Export konnte nicht gelesen werden.');
            }

            return ['archive' => base64_encode($bytes), 'key' => $key, 'filename' => self::FILENAME];
        } finally {
            @unlink($temporary);
        }
    }

    private function writeArchive(string $path, #[SensitiveParameter] string $pdf, #[SensitiveParameter] string $key): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Der verschlüsselte SEPA-Export konnte nicht geöffnet werden.');
        }
        try {
            if (! $zip->addFromString(self::PDF_ENTRY, $pdf)
                || ! $zip->setEncryptionName(self::PDF_ENTRY, ZipArchive::EM_AES_256, $key)) {
                throw new RuntimeException('Der SEPA-Export konnte nicht verschlüsselt werden.');
            }
        } catch (\Throwable $exception) {
            $zip->unchangeAll();
            $zip->close();
            throw $exception;
        }
        if (! $zip->close()) {
            throw new RuntimeException('Der verschlüsselte SEPA-Export konnte nicht abgeschlossen werden.');
        }
    }

    private function verifyArchive(string $path, string $expectedHash, #[SensitiveParameter] string $key): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Der verschlüsselte SEPA-Export konnte nicht geprüft werden.');
        }
        try {
            $entry = $zip->statName(self::PDF_ENTRY);
            if ($zip->numFiles !== 1 || ($entry['encryption_method'] ?? null) !== ZipArchive::EM_AES_256
                || $zip->getFromName(self::PDF_ENTRY) !== false || ! $zip->setPassword($key)) {
                throw new RuntimeException('Der SEPA-Export ist nicht vollständig verschlüsselt.');
            }
            $reopened = $zip->getFromName(self::PDF_ENTRY);
            if (! is_string($reopened) || ! hash_equals($expectedHash, hash('sha256', $reopened))) {
                throw new RuntimeException('Der verschlüsselte SEPA-Export konnte nicht bestätigt werden.');
            }
        } finally {
            $zip->close();
        }
    }
}
