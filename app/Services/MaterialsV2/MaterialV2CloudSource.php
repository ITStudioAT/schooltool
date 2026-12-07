<?php

namespace App\Services\MaterialsV2;

use App\Models\School;
use App\Models\User;
use App\Services\RestaurantLiveSource;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class MaterialV2CloudSource
{
    public const int MAX_BYTES = 64 * 1024 * 1024;

    public function available(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    /** @param list<int> $selected */
    public function read(User $actor, array $selected = []): array
    {
        $school = School::query()->findOrFail($actor->school_id);
        $request = base64_encode(json_encode([
            'school' => ['id' => $school->id, 'short_name' => $school->short_name, 'long_name' => $school->long_name],
            'email' => $actor->email,
            'selected' => $selected,
            'max_bytes' => self::MAX_BYTES,
        ], JSON_THROW_ON_ERROR));

        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-File',
            base_path('scripts/materials-v2-live-read.ps1'), '-Request', $request], base_path(),
            RestaurantLiveSource::processEnvironment(), null, 120);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new RuntimeException('Der Abruf hat zu lange gedauert. Wähle eine kleinere Auswahl.');
        }

        if (! $process->isSuccessful()) {
            $stage = match (true) {
                str_contains($process->getErrorOutput(), 'at account') => 'Das eigene Superadmin-Konto konnte der LIVE-Schule nicht eindeutig zugeordnet werden.',
                str_contains($process->getErrorOutput(), 'at files') => 'Mindestens eine Anlage konnte nicht vollständig aus dem LIVE-Speicher gelesen werden.',
                default => 'Der geschützte LIVE-Zugriff konnte nicht hergestellt werden.',
            };
            throw new RuntimeException($stage);
        }

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }
}
