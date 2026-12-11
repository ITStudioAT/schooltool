<?php

namespace App\Console\Commands;

use App\Exceptions\PersonalTeachingBackupKeyUnavailable;
use App\Models\PersonalTeachingBackup;
use App\Models\School;
use App\Services\PersonalTeachingBackupLegacyMigration;
use Illuminate\Console\Command;
use Throwable;

class PersonalTeachingBackupLegacyMigrationCommand extends Command
{
    protected $signature = 'teaching:personal-backup-migrate-legacy
        {school : Exact school ID}
        {--id=* : Personal backup IDs in this school}
        {--dry-run : Authenticate and inventory records without changing them (default)}
        {--apply : Replace only explicitly listed legacy payloads after verifying them}
        {--check-legacy-key-retirement : Check every stored backup in the school without using the application encryption key}';

    protected $description = 'Verify and upgrade personal teaching backup records';

    public function handle(PersonalTeachingBackupLegacyMigration $migration): int
    {
        $schoolId = $this->positiveInt($this->argument('school'));
        $requested = array_map($this->positiveInt(...), $this->option('id'));
        $apply = (bool) $this->option('apply');
        $checkRetirement = (bool) $this->option('check-legacy-key-retirement');
        if ($schoolId === false || in_array(false, $requested, true)
            || ($apply && ($requested === [] || $this->option('dry-run')))) {
            $this->error('Geben Sie eine Schule und für jede Änderung die genauen Backup-IDs an.');

            return self::INVALID;
        }
        if ($checkRetirement && ($requested !== [] || $apply)) {
            $this->error('Die Schlüsselprüfung umfasst alle gespeicherten Backups der angegebenen Schule und ist schreibgeschützt.');

            return self::INVALID;
        }
        if ($checkRetirement && ! School::query()->useWritePdo()->whereKey($schoolId)->exists()) {
            $this->error('Die ausgewählte Schule wurde nicht gefunden.');

            return self::FAILURE;
        }

        $ids = array_values(array_unique($requested));
        $backups = PersonalTeachingBackup::query()->where('school_id', $schoolId)->useWritePdo()
            ->when($ids !== [], fn ($query) => $query->whereKey($ids));
        if ($ids !== [] && $backups->count() !== count($ids)) {
            $this->error('Mindestens eine Backup-ID gehört nicht zur ausgewählten Schule oder fehlt.');

            return self::FAILURE;
        }

        if (! $apply) {
            $this->info('Prüflauf ohne Änderungen.');
        }
        $failed = 0;
        $checked = 0;
        foreach ($backups->select('id')->lazyById(100) as $backup) {
            $checked++;
            try {
                if ($checkRetirement) {
                    if (! $migration->verifyIndependentOfApplicationKey($schoolId, $backup->id)) {
                        $failed++;
                        $this->error("Backup {$backup->id} · hängt vom Anwendungsschlüssel ab");
                    }

                    continue;
                }
                $status = $apply ? $migration->migrate($schoolId, $backup->id) : $migration->inspect($schoolId, $backup->id);
                $label = match ($status) {
                    'protected' => 'bereits mit eigenem Schlüssel geschützt',
                    'legacy-readable' => 'Altformat authentifiziert und lesbar',
                    'migrated' => 'umgestellt und erneut aus der Datenbank geprüft',
                };
                $this->line("Backup {$backup->id} · {$label}");
            } catch (PersonalTeachingBackupKeyUnavailable) {
                $failed++;
                $this->error("Backup {$backup->id} · Prüfung fehlgeschlagen, unverändert. Ein eigener Backupschlüssel fehlt oder ist nicht getrennt.");
            } catch (Throwable) {
                $failed++;
                $this->error("Backup {$backup->id} · Prüfung fehlgeschlagen, unverändert");
            }
        }
        if ($checkRetirement) {
            $this->info(sprintf('%d von %d gespeicherten Backups dieser Schule unabhängig vom Anwendungsschlüssel geprüft.', $checked - $failed, $checked));
            $this->warn('Separat gespeicherte Dateien und andere Schulen müssen zusätzlich geprüft werden.');
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function positiveInt(mixed $value): int|false
    {
        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    }
}
