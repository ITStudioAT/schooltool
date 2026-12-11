<?php

namespace Tests\Support;

use RuntimeException;
use SensitiveParameter;
use ZipArchive;

final class SepaArchiveFixture
{
    public static function readVerifiedPdf(string $encoded, #[SensitiveParameter] string $key): string
    {
        expect($key)->toMatch('/\A[a-f0-9]{48}\z/');
        $bytes = base64_decode($encoded, true);
        expect($bytes)->toBeString()->toStartWith("PK\x03\x04")->not->toContain('%PDF-');
        $path = tempnam(sys_get_temp_dir(), 'test-sepa-');
        if ($path === false) {
            throw new RuntimeException('Could not create a temporary synthetic archive.');
        }
        try {
            file_put_contents($path, $bytes);
            $zip = new ZipArchive;
            expect($zip->open($path, ZipArchive::RDONLY))->toBeTrue();
            try {
                expect($zip->numFiles)->toBe(1)
                    ->and($zip->statIndex(0)['name'])->toBe('SEPA-Mandat.pdf')
                    ->and($zip->statIndex(0)['encryption_method'])->toBe(ZipArchive::EM_AES_256)
                    ->and($zip->getFromIndex(0))->toBeFalse();
                expect($zip->setPassword('wrong-fresh-test-key'))->toBeTrue()
                    ->and($zip->getFromIndex(0))->toBeFalse();
                expect($zip->setPassword($key))->toBeTrue();
                $pdf = $zip->getFromIndex(0);
                expect($pdf)->toBeString()->toStartWith('%PDF-');

                return $pdf;
            } finally {
                $zip->close();
            }
        } finally {
            unlink($path);
        }
    }
}
