<?php

namespace App\Console\Commands;

use App\Models\MaterialCard;
use App\Models\MaterialCardAttachment;
use App\Models\TeachingCurriculum;
use App\Services\TeachingSynchronisationFiles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

#[Signature('materials:retire-legacy {manifest : JSON-Aufstellung des verifizierten Altbestands} {--apply : Alte Karten ausblenden und ihre Dateien in den privaten Archivordner verschieben}')]
#[Description('Prüft und bereinigt gesicherte Dateien der früheren Materialverwaltung')]
class RetireLegacyMaterialsCommand extends Command
{
    private const array DISKS = ['local', 's3', 'public'];

    public function handle(TeachingSynchronisationFiles $files): int
    {
        $apply = (bool) $this->option('apply');
        if ($apply && app()->isProduction() && ! app()->isDownForMaintenance()) {
            $this->error('Für die Bereinigung muss Schooltool im Wartungsmodus sein.');

            return self::FAILURE;
        }

        try {
            $manifestPath = (string) $this->argument('manifest');
            if (! is_file($manifestPath) || is_link($manifestPath)) {
                throw new RuntimeException('Die Aufstellung des gesicherten Bestands fehlt.');
            }
            $manifest = json_decode(file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($manifest) || ($manifest['format'] ?? null) !== 'schooltool-legacy-materials-v1'
                || ! is_array($manifest['cards'] ?? null) || $manifest['cards'] === [] || ! array_is_list($manifest['cards'])) {
                throw new RuntimeException('Die Aufstellung des gesicherten Bestands ist ungültig.');
            }

            $protection = $this->protectedCards();
            $plan = [];
            $preserved = 0;
            $seen = [];
            foreach ($manifest['cards'] as $record) {
                if (! is_array($record) || ! is_int($record['id'] ?? null) || ! is_int($record['school_id'] ?? null)
                    || ! is_int($record['user_id'] ?? null) || ! is_string($record['updated_at'] ?? null)
                    || ! is_array($record['attachments'] ?? null) || ! is_array($record['hashes'] ?? null)
                    || isset($seen[$record['id']])) {
                    throw new RuntimeException('Die Aufstellung enthält eine ungültige oder doppelte Materialkarte.');
                }
                $seen[$record['id']] = true;
                $card = MaterialCard::withTrashed()->findOrFail($record['id']);
                if ((int) $card->school_id !== $record['school_id'] || (int) $card->user_id !== $record['user_id']
                    || $card->getRawOriginal('updated_at') !== $record['updated_at']) {
                    throw new RuntimeException('Eine Materialkarte stimmt nicht mehr mit der Sicherung überein.');
                }
                if (isset($protection[$card->id])) {
                    $preserved++;

                    continue;
                }
                $copies = $this->verifiedCopies($files, $card, $record);
                if ($copies === null) {
                    $preserved++;

                    continue;
                }
                $plan[$card->id] = ['card' => $card, 'attachments' => $record['attachments'], 'copies' => $copies];
            }
            $copyCount = array_sum(array_map(fn (array $entry): int => count($entry['copies']), $plan));
            $this->info(count($plan).' Karten zur Bereinigung, '.$copyCount.' Dateikopien, '.$preserved.' geschützte Karten.');
            if (! $apply) {
                return self::SUCCESS;
            }

            foreach ($plan as $entry) {
                foreach ($entry['copies'] as $copy) {
                    $this->archiveCopy($files, $copy);
                }
            }

            DB::transaction(function () use ($plan): void {
                $protection = $this->protectedCards();
                foreach ($plan as $entry) {
                    $expected = $entry['card'];
                    $card = MaterialCard::withTrashed()->lockForUpdate()->findOrFail($expected->id);
                    if (isset($protection[$card->id]) || $card->getRawOriginal('updated_at') !== $expected->getRawOriginal('updated_at')
                        || $this->attachmentQuery($card)->lockForUpdate()->get()->map->getAttributes()->all() !== $entry['attachments']) {
                        throw new RuntimeException('Eine Materialkarte wurde zwischen Prüfung und Bereinigung geändert oder verknüpft.');
                    }
                    if (! $card->trashed()) {
                        // Keep the verified revision for a retry if removing a file later fails.
                        DB::table('material_cards')->where('id', $card->id)->update(['deleted_at' => now()]);
                    }
                }
            });

            foreach ($plan as $entry) {
                foreach ($entry['copies'] as $copy) {
                    $disk = Storage::disk($copy['disk']);
                    if ($disk->exists($copy['path'])
                        && ($this->fingerprint($files, $copy['disk'], $copy['path']) !== $copy['sha256']
                            || ! $disk->delete($copy['path']) || $disk->exists($copy['path']))) {
                        throw new RuntimeException('Eine Archivkopie liegt vor, aber eine Quelldatei konnte nicht vollständig bereinigt werden.');
                    }
                }
            }

            $this->info('Der geprüfte Altbestand wurde bereinigt.');

            return self::SUCCESS;
        } catch (\Exception $exception) {
            report($exception);
            $this->error('Bereinigung gestoppt. '.$exception->getMessage());

            return self::FAILURE;
        }
    }

    /** @return array<int, true> */
    private function protectedCards(): array
    {
        $ids = DB::table('teaching_curriculum_documents')->whereNotNull('material_card_id')->pluck('material_card_id')
            ->merge(DB::table('teaching_course_date_materials')->whereNotNull('source_material_card_id')->pluck('source_material_card_id'));
        $ids = $ids->merge(DB::table('material_card_attachments')->whereIn('id', function (Builder $query): void {
            $query->from('teaching_curriculum_documents')->whereNotNull('material_card_attachment_id')->select('material_card_attachment_id');
        })->orWhereIn('id', function (Builder $query): void {
            $query->from('teaching_course_date_material_attachments')->whereNotNull('source_material_card_attachment_id')->select('source_material_card_attachment_id');
        })->pluck('material_card_id'));

        $links = DB::table('material_inbox_imports')->where('import_mode', 'link')->get(['source_material_id', 'target_material_card_id']);
        $ids = $ids->merge($links->pluck('source_material_id'))->merge($links->pluck('target_material_card_id'));
        foreach (TeachingCurriculum::query()->select(['id', 'topics'])->lazyById() as $curriculum) {
            foreach ($curriculum->topics as $topic) {
                foreach ($topic['units'] as $unit) {
                    foreach ($unit['materials'] as $material) {
                        if (is_array($material) && isset($material['id'])) {
                            $ids->push($material['id']);
                        }
                    }
                }
            }
        }

        return array_fill_keys($ids->map(fn (mixed $id): int => (int) $id)->all(), true);
    }

    /** @return list<array{disk: string, path: string, sha256: string}>|null */
    private function verifiedCopies(TeachingSynchronisationFiles $files, MaterialCard $card, array $record): ?array
    {
        $attachments = $this->attachmentQuery($card)->get();
        $currentAttachments = $attachments->map->getAttributes()->all();
        if ($currentAttachments !== $record['attachments']) {
            throw new RuntimeException('Die Anhänge einer Materialkarte stimmen nicht mehr mit der Sicherung überein.');
        }

        $copies = [];
        $prefix = "materials/schools/{$card->school_id}/users/{$card->user_id}/cards/{$card->id}/";
        foreach ($attachments->where('attachment_type', MaterialCardAttachment::TYPE_FILE) as $attachment) {
            $path = (string) $attachment->file_path;
            TeachingSynchronisationFiles::assertPath($path);
            if (! str_starts_with($path, $prefix)) {
                throw new RuntimeException('Ein Dateipfad liegt außerhalb des Verzeichnisses seiner alten Materialkarte.');
            }
            if (DB::table('material_v2_attachments')->where('path', $path)->exists()
                || DB::table('teaching_curriculum_documents')->where('file_path', $path)->exists()
                || DB::table('teaching_course_date_material_attachments')->where('file_path', $path)->exists()
                || DB::table('material_card_attachments')->where('file_path', $path)->where('id', '!=', $attachment->id)->exists()) {
                return null;
            }
            $sha256 = $record['hashes'][$attachment->id] ?? '';
            if (! is_string($sha256) || preg_match('/\A[0-9a-f]{64}\z/', $sha256) !== 1) {
                throw new RuntimeException('Für einen Anhang fehlt ein verifizierter Sicherungsnachweis.');
            }
            $found = false;
            foreach (self::DISKS as $disk) {
                $copy = ['disk' => $disk, 'path' => $path, 'sha256' => $sha256];
                if (! Storage::disk($disk)->exists($path)) {
                    if (Storage::disk('local')->exists($this->archivePath($copy))) {
                        $found = $this->fingerprint($files, 'local', $this->archivePath($copy)) === $sha256 || $found;
                    }

                    continue;
                }
                if ($this->fingerprint($files, $disk, $path) !== $sha256) {
                    throw new RuntimeException('Eine Speicherkopie weicht von der bestätigten Sicherung ab.');
                }
                $found = true;
                $copies[] = $copy;
            }
            if (! $found) {
                throw new RuntimeException('Eine gesicherte Originaldatei fehlt im aktiven Speicher und im privaten Archiv.');
            }
        }

        return $copies;
    }

    /** @return \Illuminate\Database\Eloquent\Builder<MaterialCardAttachment> */
    private function attachmentQuery(MaterialCard $card): \Illuminate\Database\Eloquent\Builder
    {
        return MaterialCardAttachment::withTrashed()->where('material_card_id', $card->id)->orderBy('id')
            ->select(['id', 'attachment_type', 'file_path', 'updated_at', 'deleted_at']);
    }

    /** @param array{disk: string, path: string, sha256: string} $copy */
    private function archiveCopy(TeachingSynchronisationFiles $files, array $copy): void
    {
        $archive = Storage::disk('local');
        $target = $this->archivePath($copy);
        if (! $archive->exists($target)) {
            $stream = Storage::disk($copy['disk'])->readStream($copy['path']);
            if (! is_resource($stream)) {
                throw new RuntimeException('Eine Quelldatei konnte nicht für das private Archiv geöffnet werden.');
            }
            try {
                if (! $archive->put($target, $stream)) {
                    throw new RuntimeException('Eine Datei konnte nicht im privaten Archiv gespeichert werden.');
                }
            } finally {
                fclose($stream);
            }
        }
        if ($this->fingerprint($files, 'local', $target) !== $copy['sha256']) {
            throw new RuntimeException('Eine Datei im privaten Archiv stimmt nicht mit der Sicherung überein.');
        }
    }

    /** @param array{disk: string, path: string, sha256: string} $copy */
    private function archivePath(array $copy): string
    {
        return "materials-retired/{$copy['disk']}/{$copy['path']}";
    }

    private function fingerprint(TeachingSynchronisationFiles $files, string $diskName, string $path): string
    {
        $disk = Storage::disk($diskName);
        if (config("filesystems.disks.{$diskName}.driver") === 'local') {
            $files->assertCanonicalFile($disk->path($path), $disk->path(''));
        }
        $stream = $disk->readStream($path);
        if (! is_resource($stream)) {
            throw new RuntimeException('Eine Datei konnte für den Prüfsummenabgleich nicht gelesen werden.');
        }
        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }
}
