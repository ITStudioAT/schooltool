<?php

namespace App\Services;

use App\Models\School;
use App\Models\SchoolLifecycleArchive;
use App\Models\Schoolyear;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class SchoolLifecycleService
{
    public function __construct(
        private readonly ProfileSecurityConfirmation $confirmation,
        private readonly UserService $accounts,
    ) {}

    public function preview(User $actor, array $context): array
    {
        return DB::transaction(function () use ($actor, $context): array {
            $plan = $this->plan($actor, $context['action'], $context['ids']);

            return [
                'schools' => array_column($plan, 'summary'),
                'preview' => $this->digest($plan),
            ];
        });
    }

    public function apply(User $actor, Request $request, array $context): void
    {
        DB::transaction(function () use ($actor, $request, $context): void {
            $plan = $this->plan($actor, $context['action'], $context['ids']);
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($actor->hasRole('super_admin') && ! $actor->isExplicitlyInactive(), 403);
            abort_if(in_array((int) $actor->school_id, $context['ids'], true), 409, 'Die Ihnen zugeordnete Schule ist geschützt.');
            abort_unless(hash_equals($this->digest($plan), $context['preview']), 409,
                'Der Umfang hat sich geändert. Laden Sie die Vorschau erneut.');
            $this->confirmation->assertConfirmed($request, $actor, ProfileSecurityConfirmation::SCHOOL_DELETION,
                consume: true, context: $context);

            foreach ($plan as $entry) {
                if ($context['action'] === 'archive') {
                    $this->archive($actor, $entry);
                } else {
                    $this->restore($actor, $entry);
                }
            }
        });
    }

    private function plan(User $actor, string $action, array $ids): array
    {
        $schools = School::withTrashed()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        abort_unless($schools->count() === count($ids), 404);
        $plan = [];
        foreach ($schools as $school) {
            $archive = $action === 'archive';
            abort_if($school->id === 1 || $school->id === (int) $actor->school_id, 409,
                'Eine geschützte oder die Ihnen zugeordnete Schule kann hier nicht archiviert werden.');
            abort_unless($school->trashed() !== $archive, 409, 'Der Status dieser Schule hat sich geändert.');
            $users = $school->users()->orderBy('id')->lockForUpdate()->get();
            $years = $school->schoolyears()->orderBy('id')->lockForUpdate()->get();
            $record = SchoolLifecycleArchive::query()->where('school_id', $school->id)
                ->whereNull('restored_at')->lockForUpdate()->first();
            $states = $users->mapWithKeys(fn (User $user): array => [$user->id => $this->accounts->securityState($user)])->all();

            $files = $this->retainedFiles($school);
            if ($archive) {
                abort_if($record !== null, 409, 'Diese Schule hat bereits einen offenen Archiveintrag.');
                $this->assertCanArchive($school, $users->count(), $years->all());
            } else {
                abort_unless($record, 409, 'Für diese Schule fehlt der Wiederherstellungsstand.');
                $saved = $record->restore_state;
                $inactiveAccounts = array_map(fn (array $state): array => array_replace($state, ['is_active' => false]), $saved['accounts']);
                abort_unless($inactiveAccounts === $states, 409,
                    'Die gesicherten Konten stimmen mit dem Archiv nicht überein.');
                abort_if(array_diff($saved['private_paths'], $files['private_paths']) !== [] || ($saved['logo'] && ! $files['logo']),
                    409, 'Zum Archiv gehörende Dateien fehlen. Stellen Sie diese aus der Datensicherung wieder her.');
            }

            $plan[] = [
                'school' => $school,
                'users' => $users,
                'record' => $record,
                'states' => $states,
                'manifest' => [
                    'school' => $school->getRawOriginal(),
                    'accounts' => $states,
                    'schoolyears' => $years->map(fn (Schoolyear $year): array => $year->getRawOriginal())->all(),
                    'private_paths' => $files['private_paths'],
                    'logo' => $files['logo'],
                    'record_id' => $record?->id,
                    'action' => $action,
                ],
                'summary' => [
                    'id' => $school->id,
                    'name' => $school->long_name,
                    'accounts' => count($states),
                    'schoolyears' => $years->count(),
                    'private_files' => count($files['private_paths']),
                    'logo' => $files['logo'],
                ],
            ];
        }

        return $plan;
    }

    private function assertCanArchive(School $school, int $accountCount, array $years): void
    {
        $name = $school->long_name;
        abort_if($school->schoolLicences()->exists() || $school->schoolUserLicences()->exists(), 409,
            "Schule '{$name}' kann nicht archiviert werden, weil ihr Lizenzen zugeordnet sind.");
        abort_if($accountCount > 1 || $school->registers()->exists(), 409,
            "Schule '{$name}' hat noch Konten oder Anmeldungen.");
        foreach ($years as $year) {
            abort_if($year->hasDependencies(), 409, "Ein Schuljahr der Schule '{$name}' hat noch Abhängigkeiten.");
        }
    }

    private function retainedFiles(School $school): array
    {
        $disk = Storage::disk('local');
        $id = (int) $school->id;
        $paths = array_merge(
            $disk->allFiles((string) $id),
            $disk->allFiles("materials/schools/{$id}"),
            $disk->allFiles("materials/temp/{$id}"),
        );
        sort($paths, SORT_STRING);
        $logo = $school->logo;

        return [
            'private_paths' => $paths,
            'logo' => is_string($logo) && basename($logo) === $logo && Storage::disk('public')->exists('images/logos/'.$logo),
        ];
    }

    private function digest(array $plan): string
    {
        return hash_hmac('sha256', json_encode(array_column($plan, 'manifest'), JSON_THROW_ON_ERROR), Crypt::getKey());
    }

    private function archive(User $actor, array $entry): void
    {
        $school = $entry['school'];
        $record = SchoolLifecycleArchive::create([
            'school_id' => $school->id,
            'archived_by' => $actor->id,
            'archived_at' => now(),
            'restore_state' => $entry['manifest'],
        ]);
        abort_unless($record->fresh()->restore_state === $entry['manifest'], 500,
            'Der Wiederherstellungsstand konnte nicht geprüft werden.');
        foreach ($entry['users'] as $user) {
            $user->forceFill(['is_active' => false, 'uuid' => null, 'uuid_at' => null])->save();
            $this->accounts->finishAdministration($actor, $user, $entry['states'][$user->id], emailChanged: false);
        }
        $school->delete();
    }

    private function restore(User $actor, array $entry): void
    {
        $school = $entry['school'];
        $record = $entry['record'];
        $school->restore();
        $states = $record->restore_state['accounts'];
        foreach ($entry['users'] as $user) {
            $user->forceFill(['is_active' => $states[$user->id]['is_active']])->save();
        }
        $record->update(['restored_by' => $actor->id, 'restored_at' => now()]);
    }
}
