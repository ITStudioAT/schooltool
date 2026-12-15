<?php

namespace App\Services;

use App\Models\School;
use JsonException;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class TeachingLiveSource
{
    private const int MAX_SNAPSHOT_BYTES = 384 * 1024 * 1024;

    /** @param  list<string>  $reusedFileHashes */
    public function snapshot(School $school, bool $includeFileContents = true, array $reusedFileHashes = []): array
    {
        $request = base64_encode(json_encode(['school' => ['id' => $school->id,
            'short_name' => $school->short_name, 'long_name' => $school->long_name],
            'include_file_contents' => $includeFileContents,
            'reused_file_hashes' => $reusedFileHashes], JSON_THROW_ON_ERROR));
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-File',
            base_path('scripts/teaching-live-read.ps1')], base_path(),
            RestaurantLiveSource::processEnvironment(), $request, 600);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new RuntimeException('Der geschützte Live-Lesezugriff hat zu lange gedauert. Es wurde nichts übernommen.');
        }
        if (! $process->isSuccessful()) {
            $stages = ['bootstrap' => 'Initialisierung', 'read_only_connection' => 'geschützte Leseverbindung',
                'school_identity' => 'Schulidentität', 'schema' => 'Schema', 'teaching_rows' => 'Unterrichtsgraph',
                'files' => 'Dateien (fehlend, geändert, unsicher oder größer als 256 MiB)', 'encoding' => 'Übertragungsgröße',
                'configuration' => 'SSH-Konfiguration', 'program' => 'lokales Exportprogramm', 'ssh' => 'SSH-Verbindung'];
            preg_match('/Teaching (?:read-only export failed|local read failed) at ([a-z_]+)/', $process->getErrorOutput(), $match);
            $stage = $stages[$match[1] ?? ''] ?? 'Cloud-Lesezugriff';
            if (preg_match('/Teaching diagnostic: ([A-Za-z0-9+\/=]+)/', $process->getErrorOutput(), $diagnostic)) {
                $stage .= ' · '.base64_decode($diagnostic[1], true);
            }
            throw new RuntimeException("Der geschützte Live-Lesezugriff wurde blockiert: {$stage}. Es wurde nichts übernommen.");
        }

        $compressed = $process->getOutput();
        $json = strlen($compressed) <= self::MAX_SNAPSHOT_BYTES ? @gzdecode($compressed, self::MAX_SNAPSHOT_BYTES) : false;
        if ($json === false || strlen($json) > self::MAX_SNAPSHOT_BYTES) {
            throw new RuntimeException('Die komprimierte Live-Antwort ist beschädigt oder zu groß. Es wurde nichts übernommen.');
        }

        try {
            $snapshot = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Live hat keinen gültigen Unterrichtsstand geliefert. Es wurde nichts übernommen.');
        }
        if (! is_array($snapshot)) {
            throw new RuntimeException('Live hat keinen gültigen Unterrichtsstand geliefert. Es wurde nichts übernommen.');
        }

        return $snapshot;
    }
}
