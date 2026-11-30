<?php

namespace App\Services;

use App\Exceptions\DropboxExerciseRequestFailed;
use App\Jobs\PrepareNetworkTestDropboxFolder;
use App\Models\DropboxConnection;
use App\Models\NetworkTest;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseWork;
use App\Models\TeachingWorkDropboxFolder;
use App\Models\TeachingWorkModuleLink;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class NetworkTestDropboxFolders
{
    private const SetupSteps = ['target', 'folder', 'structure', 'documents', 'confirmation'];

    public function __construct(
        private DropboxWorkImport $dropbox,
        private TeachingDirectAssessment $assessments,
        private NetworkTestAssessmentPdf $assessmentPdf,
    ) {}

    /** @return array{status: string, name: ?string, message: ?string, steps: list<array{key: string, state: string}>}|null */
    public static function summary(NetworkTest $test): ?array
    {
        $setup = $test->dropbox_setup;
        if ($setup === null) {
            return null;
        }

        $status = $setup['status'];
        $completed = $status === 'ready' ? count(self::SetupSteps) : (int) ($setup['completed_steps'] ?? 0);
        $steps = [];
        foreach (self::SetupSteps as $index => $key) {
            $steps[] = ['key' => $key, 'state' => match (true) {
                $index < $completed => 'complete',
                $index > $completed => 'waiting',
                $status === 'failed' => 'failed',
                ($setup['processing'] ?? false) => 'running',
                default => 'waiting',
            }];
        }

        return [
            'status' => $setup['status'],
            'name' => $status === 'ready' ? ($setup['name'] ?? null) : null,
            'message' => $setup['message'] ?? null,
            'steps' => $steps,
        ];
    }

    /** @return array{id: string, path: string}|null */
    public static function assessmentTarget(NetworkTest $test): ?array
    {
        $setup = $test->dropbox_setup ?? [];

        return ($setup['status'] ?? null) === 'ready' && isset($setup['folder_id'], $setup['root_path'], $setup['name'])
            ? ['id' => $setup['folder_id'], 'path' => $setup['root_path'].'/'.$setup['name']]
            : null;
    }

    public function assessmentFolder(NetworkTest $test, DropboxConnection $connection): array
    {
        $target = self::assessmentTarget($test);
        abort_unless($target, 422, 'Für diesen Netzwerktest ist kein fertiger Prüfungsordner zugeordnet.');
        $this->confirmedRoot($connection, $test->dropbox_setup);
        $folder = $this->dropbox->findFolderById($connection, $target['id']);
        abort_unless($folder && $folder['path_lower'] === mb_strtolower($target['path']) && $this->isPrivateFolder($folder),
            409, 'Der zugeordnete Netzwerktest-Ordner wurde verschoben, geteilt oder gelöscht.');

        return $folder;
    }

    public function linkedAssessmentFolder(NetworkTest $test, TeachingCourseWork $work, DropboxConnection $connection): array
    {
        if (self::assessmentTarget($test)) {
            return $this->assessmentFolder($test, $connection);
        }
        $link = app(DropboxModuleLinks::class)->current($work);
        if ($link) {
            abort_unless($link->dropbox_connection_id === $connection->id && $link->account_id === $connection->account_id,
                409, 'Die Dropbox-Verbindung gehört nicht zur gespeicherten Netzwerktest-Zuordnung.');
            $module = $this->dropbox->findFolderById($connection, $link->folder_id);
            abort_unless($module && $this->isPrivateFolder($module) && $module['path_lower'] === mb_strtolower($link->folder_path),
                409, 'Der verknüpfte Modulordner wurde verschoben, geteilt oder gelöscht.');
            $root = $this->dropbox->findExerciseChildFolder($connection, $module, 'Leistungsfeststellungen');
            $folder = $root && $this->isPrivateFolder($root)
                ? $this->dropbox->findExerciseChildFolder($connection, $root, $this->folderName($test, $work->teachingCourse))
                : null;
        } else {
            $binding = TeachingWorkDropboxFolder::query()->where('teaching_course_work_id', $work->id)
                ->where('dropbox_connection_id', $connection->id)->first();
            $folder = $binding ? $this->dropbox->findFolderById($connection, $binding->folder_id) : null;
        }
        abort_unless($folder && $this->isPrivateFolder($folder)
            && $this->dropbox->findExerciseChildFolder($connection, $folder, 'Kandidaten')
            && $this->dropbox->findExerciseChildFolder($connection, $folder, 'Beurteilungen'),
            422, 'Im zugeordneten Dropbox-Bestand ist kein eindeutiger Netzwerktest-Prüfungsordner mit Kandidaten und Beurteilungen vorhanden.');

        return $folder;
    }

    /** @return array{folder: array, artifact_folders_ready: bool} */
    public function legacyExportTarget(NetworkTest $test, TeachingCourseWork $work, DropboxConnection $connection): array
    {
        $links = app(DropboxModuleLinks::class);
        $link = $links->current($work);
        if ($link === null) {
            return ['folder' => $this->linkedAssessmentFolder($test, $work, $connection), 'artifact_folders_ready' => true];
        }

        $date = $work->date_for_all_groups?->format('Y-m-d');
        if ($date === null) {
            $dates = app(TeachingAssessmentTargetGuard::class)->dates($work);
            $date = count($dates) === 1 ? $dates[0] : null;
        }
        abort_unless($date !== null && $link->dropbox_connection_id === $connection->id && $link->account_id === $connection->account_id,
            409, 'Dropbox-Verbindung oder Durchführungstermin sind nicht eindeutig zugeordnet.');
        $module = $this->dropbox->findFolderById($connection, $link->folder_id);
        abort_unless($module && $this->isPrivateFolder($module) && $module['path_lower'] === mb_strtolower($link->folder_path),
            409, 'Der verknüpfte Modulordner wurde verschoben, geteilt oder gelöscht.');

        ['folder' => $folder] = $links->verifiedExerciseStatus($connection, $work, $link, $date);
        $hasConflict = TeachingWorkDropboxFolder::query()->where('dropbox_connection_id', $connection->id)
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('teaching_course_work_id', $work->id)->where('folder_id', '!=', $folder['id']))
                ->orWhere(fn ($query) => $query->where('teaching_course_work_id', '!=', $work->id)->where('folder_id', $folder['id'])))
            ->exists();
        abort_unless($this->isPrivateFolder($folder) && ! $hasConflict,
            409, 'Der bestätigte Prüfungsordner widerspricht einer gespeicherten Dropbox-Zuordnung.');

        return [
            'folder' => $folder,
            'artifact_folders_ready' => $this->dropbox->findExerciseChildFolder($connection, $folder, 'Kandidaten') !== null
                && $this->dropbox->findExerciseChildFolder($connection, $folder, 'Beurteilungen') !== null,
        ];
    }

    public static function hasAssessmentBinding(NetworkTest $test): bool
    {
        return self::assessmentTarget($test) !== null || ($test->teaching_course_work_id
            && (TeachingWorkModuleLink::query()->where('teaching_course_work_id', $test->teaching_course_work_id)->exists()
                || TeachingWorkDropboxFolder::query()->where('teaching_course_work_id', $test->teaching_course_work_id)->exists()));
    }

    public function queueNew(NetworkTest $test): void
    {
        $key = (string) Str::uuid();
        $test->forceFill(['dropbox_setup' => ['key' => $key, 'run' => $key, 'status' => 'pending',
            'required_for_work' => $test->teaching_course_work_id !== null]])->save();
        $this->dispatch($test->id, $key);
    }

    public function prepareLinkedTest(NetworkTest $test): void
    {
        $setup = $test->dropbox_setup ?? [];
        abort_if(($setup['status'] ?? null) === 'pending', 422,
            'Die Dropbox-Ordneranlage dieses Tests läuft noch. Bitte warte auf ihren Abschluss.');
        if (! isset($setup['stage_id']) && ! isset($setup['folder_id'])) {
            if (isset($setup['root_id'], $setup['key'])) {
                [, $connection] = $this->context($test);
                $root = $this->confirmedRoot($connection, $setup);
                abort_if($this->dropbox->findExerciseChildFolder($connection, $root, 'Schooltool-Netzwerktest-'.$setup['key']),
                    422, 'Für diesen Test gibt es bereits einen begonnenen Dropbox-Ordner. Bitte schließe zuerst seine Anlage ab.');
            }
            $this->queueNew($test);

            return;
        }

        [$course, $connection] = $this->context($test);
        $module = $this->linkedModule($test, $connection);
        $root = $module ? $this->dropbox->findExerciseChildFolder($connection, $module, 'Leistungsfeststellungen') : null;
        $folder = $root ? $this->dropbox->findExerciseChildFolder($connection, $root, $this->folderName($test, $course)) : null;
        abort_unless(($setup['status'] ?? null) === 'ready' && $root && $this->isPrivateFolder($root)
            && $folder && $this->isPrivateFolder($folder) && $folder['id'] === ($setup['folder_id'] ?? null)
            && ($setup['root_id'] ?? null) === $root['id'] && ($setup['connection_id'] ?? null) === $connection->id
            && ($setup['account_id'] ?? null) === $connection->account_id
            && ($setup['candidate_digest'] ?? null) === $this->candidateDigest($this->candidateNames($test, $course)),
            422, 'Der vorhandene Testordner gehört zu einem anderen Modul, Termin oder Teilnehmerkreis.');
    }

    public function retry(NetworkTest $test, ?string $rootId): NetworkTest
    {
        return DB::transaction(function () use ($test, $rootId): NetworkTest {
            $locked = NetworkTest::query()->lockForUpdate()->findOrFail($test->id);
            $setup = $locked->dropbox_setup;
            abort_if($setup === null, 404);
            if ($setup['status'] !== 'failed') {
                return $locked;
            }
            abort_if(isset($setup['root_id']) && $rootId !== null && $rootId !== $setup['root_id'], 409,
                'Die begonnene Anlage gehört bereits zu einem anderen Dropbox-Ziel.');
            $run = (string) Str::uuid();
            $locked->forceFill(['dropbox_setup' => array_replace($setup, [
                'run' => $run, 'status' => 'pending', 'message' => null, 'processing' => false,
                'requested_root' => $rootId ?? ($setup['requested_root'] ?? null),
            ])])->save();
            $this->dispatch($locked->id, $run);

            return $locked;
        }, 3);
    }

    /** @return list<array{id: string, label: string}> */
    public function options(NetworkTest $test): array
    {
        abort_if($test->dropbox_setup === null, 404);
        if (isset($test->dropbox_setup['root_id'])) {
            return [];
        }
        [$course, $connection] = $this->context($test);
        $module = $this->linkedModule($test, $connection);
        $root = $module ? $this->dropbox->findExerciseChildFolder($connection, $module, 'Leistungsfeststellungen') : null;
        $roots = $module ? array_filter([$root], fn (?array $root): bool => $root && $this->isPrivateFolder($root))
            : $this->roots($test, $course, $connection);

        return array_values(array_map(
            fn (array $root): array => ['id' => $root['id'], 'label' => $root['path_display'] ?? $root['path_lower']],
            $roots,
        ));
    }

    private function dispatch(int $testId, string $run): void
    {
        DB::afterCommit(function () use ($testId, $run): void {
            try {
                PrepareNetworkTestDropboxFolder::dispatch($testId, $run);
            } catch (Throwable $exception) {
                $this->markFailed($testId, $run, 'Die Ordneranlage konnte nicht eingeplant werden.');
                report($exception);
            }
        });
    }

    public function prepare(int $testId, string $run): void
    {
        $test = NetworkTest::query()->find($testId);
        if (! $test || ! $this->isPendingRun($test, $run)) {
            return;
        }

        try {
            $setup = $test->dropbox_setup;
            $this->checkpoint($test, $setup, ['processing' => true, 'completed_steps' => 0]);
            [$course, $connection] = $this->context($test);
            $names = $this->candidateNames($test, $course);
            $candidateDigest = $this->candidateDigest($names);
            $root = isset($setup['root_id'])
                ? $this->confirmedRoot($connection, $setup)
                : $this->chooseRoot($test, $course, $connection, $setup['requested_root'] ?? null);
            if (isset($setup['root_id']) && $test->teaching_course_work_id) {
                $module = $this->linkedModule($test, $connection);
                abort_unless(($setup['name'] ?? null) === $this->folderName($test, $course)
                    && (! $module || dirname($root['path_lower']) === $module['path_lower']),
                    409, 'Modul, Titel oder Durchführungstermin stimmen nicht mehr mit der begonnenen Ordneranlage überein.');
            }
            if (! isset($setup['root_id'])) {
                $setup += [
                    'root_id' => $root['id'], 'root_path' => $root['path_lower'],
                    'connection_id' => $connection->id, 'account_id' => $connection->account_id,
                    'name' => $this->folderName($test, $course), 'candidate_digest' => $candidateDigest,
                ];
            }
            abort_unless($setup['candidate_digest'] === $candidateDigest, 409,
                'Die zugeordneten Personen haben sich seit Beginn der Ordneranlage geändert.');
            $this->checkpoint($test, $setup, ['completed_steps' => 1]);

            $this->prepareTree($test, $connection, $root, $setup, $names);
        } catch (ValidationException $exception) {
            if ($exception instanceof DropboxExerciseRequestFailed && in_array($exception->diagnostic()['category'],
                ['network', 'malformed_response', 'rate_limit', 'provider_unavailable', 'too_many_write_operations'], true)) {
                throw $exception;
            }
            $this->markFailed($testId, $run, (string) ($exception->errors()['dropbox'][0] ?? 'Dropbox konnte nicht geprüft werden.'));
        } catch (HttpExceptionInterface $exception) {
            if (! in_array($exception->getStatusCode(), [409, 422], true)) {
                throw $exception;
            }
            $this->markFailed($testId, $run, $exception->getMessage());
        } finally {
            if ($test->dropbox_setup['processing'] ?? false) {
                NetworkTest::query()->whereKey($testId)->where('dropbox_setup->run', $run)
                    ->where('dropbox_setup->status', 'pending')->update(['dropbox_setup->processing' => false]);
            }
        }
    }

    public function markFailed(int $testId, string $run, string $message): void
    {
        DB::transaction(function () use ($testId, $run, $message): void {
            $test = NetworkTest::query()->lockForUpdate()->find($testId);
            if ($test && $this->isPendingRun($test, $run)) {
                $test->forceFill(['dropbox_setup' => array_replace($test->dropbox_setup, [
                    'status' => 'failed', 'message' => $message, 'processing' => false,
                ])])->save();
            }
        }, 3);
    }

    private function isPendingRun(NetworkTest $test, string $run): bool
    {
        return ($test->dropbox_setup['status'] ?? null) === 'pending' && $test->dropbox_setup['run'] === $run;
    }

    private function checkpoint(NetworkTest $test, array &$setup, array $changes): void
    {
        $setup = array_replace($setup, $changes);
        $changed = NetworkTest::query()->whereKey($test->id)->where('dropbox_setup->run', $setup['run'])
            ->where('dropbox_setup->status', 'pending')
            ->update(['dropbox_setup' => json_encode($setup, JSON_THROW_ON_ERROR)]);
        abort_unless($changed === 1 || NetworkTest::query()->whereKey($test->id)->where('dropbox_setup->run', $setup['run'])
            ->where('dropbox_setup->status', 'pending')->exists(), 409, 'Die Dropbox-Ordneranlage wurde zwischenzeitlich geändert.');
        $test->forceFill(['dropbox_setup' => $setup]);
    }

    /** @return array{TeachingCourse, DropboxConnection} */
    private function context(NetworkTest $test): array
    {
        $course = $test->teachingCourse()->with('user')->firstOrFail();
        $owner = app(NetworkTestService::class)->courseOwner($course);
        abort_unless($owner && (int) $test->owner_id === (int) $owner->id, 422,
            'Der Test ist keinem aktiven Lehrkraftkonto dieses Kurses zugeordnet.');
        $connection = $this->dropbox->connection($owner);
        abort_unless($this->dropbox->canWrite($connection), 422, 'Bitte Dropbox mit Schreibzugriff verbinden.');

        return [$course, $connection];
    }

    /** @return array<string, array> */
    private function linkedModule(NetworkTest $test, DropboxConnection $connection): ?array
    {
        $link = $test->teaching_course_work_id
            ? TeachingWorkModuleLink::query()->where('teaching_course_work_id', $test->teaching_course_work_id)->first()
            : null;
        if (! $link) {
            return null;
        }
        abort_unless($link->dropbox_connection_id === $connection->id && $link->account_id === $connection->account_id,
            409, 'Das verknüpfte Lernmodul gehört zu einer anderen Dropbox-Verbindung.');
        $module = $this->dropbox->findFolderById($connection, $link->folder_id);
        abort_unless($module && $this->isPrivateFolder($module) && strcasecmp($module['path_lower'], $link->folder_path) === 0,
            409, 'Das verknüpfte Lernmodul wurde verschoben, geteilt oder gelöscht.');

        return $module;
    }

    private function roots(NetworkTest $test, TeachingCourse $course, DropboxConnection $connection): array
    {
        $workIds = $course->teachingCourseWorks()->select('teaching_course_works.id');
        $roots = [];
        $localRoots = [];
        $bindings = TeachingWorkModuleLink::query()->whereIn('teaching_course_work_id', clone $workIds)
            ->where('dropbox_connection_id', $connection->id)->where('account_id', $connection->account_id)->get();
        foreach ($bindings as $binding) {
            $module = $this->dropbox->findFolderById($connection, $binding->folder_id);
            if (! $module || strcasecmp($module['path_lower'], $binding->folder_path) !== 0 || ! $this->isPrivateFolder($module)) {
                continue;
            }
            $root = $this->dropbox->findExerciseChildFolder($connection, $module, 'Leistungsfeststellungen');
            if ($root) {
                $roots[$root['id']] = $root;
                if ($binding->teaching_course_work_id === $test->teaching_course_work_id) {
                    $localRoots[$root['id']] = $root;
                }
            }
        }
        $legacy = TeachingWorkDropboxFolder::query()->whereIn('teaching_course_work_id', $workIds)
            ->where('dropbox_connection_id', $connection->id)->get();
        foreach ($legacy as $binding) {
            $folder = $this->dropbox->findFolderById($connection, $binding->folder_id);
            if (! $folder || ! $this->isPrivateFolder($folder)) {
                continue;
            }
            $parentPath = dirname($folder['path_lower']);
            if (basename($folder['path_lower']) === 'leistungsfeststellungen') {
                $root = $folder;
            } elseif (basename($parentPath) === 'leistungsfeststellungen') {
                $candidate = $this->dropbox->metadata($connection, $parentPath);
                $root = $this->dropbox->findFolderById($connection, $candidate['id']);
            } else {
                continue;
            }
            if ($root && $this->isPrivateFolder($root) && mb_strtolower($root['name']) === 'leistungsfeststellungen') {
                $roots[$root['id']] = $root;
                if ($binding->teaching_course_work_id === $test->teaching_course_work_id) {
                    $localRoots[$root['id']] = $root;
                }
            }
        }

        return $localRoots ?: $roots;
    }

    private function chooseRoot(NetworkTest $test, TeachingCourse $course, DropboxConnection $connection, ?string $requested): array
    {
        $module = $this->linkedModule($test, $connection);
        if ($module) {
            $root = $this->dropbox->findExerciseChildFolder($connection, $module, 'Leistungsfeststellungen');
            abort_if($requested !== null && ($root['id'] ?? null) !== $requested, 409,
                'Der ausgewählte Dropbox-Ordner gehört nicht zum verbundenen Lernmodul.');
            abort_if($root && ! $this->isPrivateFolder($root), 409, 'Der zugeordnete Dropbox-Zielordner ist geteilt.');

            return $root ?? $this->ensureChild($connection, $module, 'Leistungsfeststellungen');
        }
        $roots = $this->roots($test, $course, $connection);
        abort_if($roots === [], 422, 'Für diesen Kurs ist kein vorhandener Dropbox-Ordner „Leistungsfeststellungen“ bestätigt.');
        if ($requested !== null) {
            abort_unless(isset($roots[$requested]), 409, 'Der ausgewählte Dropbox-Ordner ist für diesen Kurs nicht bestätigt.');

            return $roots[$requested];
        }
        abort_unless(count($roots) === 1, 409, 'Für diesen Kurs sind mehrere Dropbox-Ziele bestätigt. Bitte eines auswählen.');

        return reset($roots);
    }

    private function confirmedRoot(DropboxConnection $connection, array $setup): array
    {
        abort_unless($connection->id === $setup['connection_id'] && $connection->account_id === $setup['account_id'],
            409, 'Die Dropbox-Verbindung hat sich seit Beginn der Ordneranlage geändert.');
        $root = $this->dropbox->findFolderById($connection, $setup['root_id']);
        abort_unless($root && $root['path_lower'] === $setup['root_path'] && $this->isPrivateFolder($root),
            409, 'Der zugeordnete Dropbox-Zielordner wurde verschoben, geteilt oder gelöscht.');

        return $root;
    }

    private function isPrivateFolder(array $folder): bool
    {
        return empty($folder['sharing_info']) && ($folder['has_explicit_shared_members'] ?? false) !== true
            && ! $this->dropbox->isTemporaryFolderPath($folder['path_lower']);
    }

    /** @return array<int|string, string> */
    private function candidateNames(NetworkTest $test, TeachingCourse $course): array
    {
        $names = app(NetworkTestService::class)->participants($test, $course)
            ->map(fn (User $student): string => $this->assessments->personName([
                'first_name' => $student->first_name, 'last_name' => $student->last_name,
            ]))->all();
        abort_unless(count($names) === count(array_unique(array_map(mb_strtolower(...), $names))),
            409, 'Zwei zugeordnete Personen benötigen denselben Ordnernamen. Bitte zuerst die Kursliste prüfen.');
        ksort($names);

        return $names;
    }

    private function candidateDigest(array $names): string
    {
        return hash('sha256', json_encode($names, JSON_THROW_ON_ERROR));
    }

    private function folderName(NetworkTest $test, TeachingCourse $course): string
    {
        $work = $test->teachingCourseWork;
        $dates = $work ? app(TeachingAssessmentTargetGuard::class)->dates($work) : [];
        $date = $work?->date_for_all_groups?->format('Y-m-d') ?? (count($dates) === 1 ? $dates[0] : null)
            ?? ($test->starts_at !== null
                ? CarbonImmutable::createFromTimestamp($test->starts_at, config('app.timezone'))->format('Y-m-d')
                : $test->created_at->timezone(config('app.timezone'))->format('Y-m-d'));
        $group = TeachingAssessmentTargetGuard::courseGroup($course)['folder_group'] ?? "Kurs-{$course->id}";
        $name = $date.' – '.$group.' – '.trim($test->title);
        abort_unless(mb_strlen($name) <= 200 && preg_match('/[\/\\\\\x00-\x1f]/u', $name) === 0 && rtrim($name, ' .') === $name,
            422, 'Der Testtitel ist für einen Dropbox-Ordnernamen ungültig.');

        return $name;
    }

    private function prepareTree(NetworkTest $test, DropboxConnection $connection, array $root, array $setup, array $names): void
    {
        $final = $this->dropbox->findExerciseChildFolder($connection, $root, $setup['name']);
        $conflict = 'Ein anderer Dropbox-Ordner hat bereits den vorgesehenen Namen. Sein Inhalt bleibt erhalten.';
        if ($final && (! isset($setup['stage_id']) || ($setup['existing_exercise'] ?? false))) {
            abort_if(isset($setup['stage_id']) && $setup['stage_id'] !== $final['id'], 409, $conflict);
            $this->verifyExistingExercise($test, $connection, $final, $conflict);
            $setup['stage_id'] = $final['id'];
            $setup['existing_exercise'] = true;
        }
        abort_if($final && $final['id'] !== ($setup['stage_id'] ?? null), 409, $conflict);

        $workingName = 'Schooltool-Netzwerktest-'.$setup['key'];
        if ($final === null) {
            $stage = $this->dropbox->findExerciseChildFolder($connection, $root, $workingName);
            if (isset($setup['stage_id'])) {
                abort_unless($stage && $stage['id'] === $setup['stage_id'], 409,
                    'Der begonnene Dropbox-Ordner ist am bestätigten Pfad nicht verfügbar.');
            }
            $stage ??= $this->dropbox->createExerciseChildFolder($connection, $root['id'], $workingName, $root['path_lower']);
            $setup['stage_id'] = $stage['id'];
        } else {
            $stage = $final;
        }
        abort_unless($this->isPrivateFolder($stage), 409, 'Der Prüfungsordner ist geteilt.');
        $this->checkpoint($test, $setup, ['completed_steps' => 2]);

        $candidates = $this->ensureChild($connection, $stage, 'Kandidaten');
        $this->ensureChild($connection, $stage, 'Beurteilungen');
        foreach ($names as $name) {
            $person = $this->ensureChild($connection, $candidates, $name);
            foreach (['Angaben', 'Abgaben', 'Auswertung'] as $section) {
                $this->ensureChild($connection, $person, $section);
            }
        }
        $this->checkpoint($test, $setup, ['completed_steps' => 3]);

        $this->ensureAssessmentPdf($test, $connection, $stage);
        $this->checkpoint($test, $setup, ['completed_steps' => 4]);

        $folder = $final
            ? $this->dropbox->findExerciseChildFolder($connection, $root, $setup['name'])
            : $this->dropbox->moveExamFolder($connection, $stage['id'],
                ($root['path_display'] ?? $root['path_lower']).'/'.$workingName,
                ($root['path_display'] ?? $root['path_lower']).'/'.$setup['name']);
        abort_unless($folder && $folder['id'] === $stage['id'] && $this->isPrivateFolder($folder),
            409, 'Der endgültige Prüfungsordner konnte nicht bestätigt werden.');
        $this->checkpoint($test, $setup, [
            'status' => 'ready', 'folder_id' => $folder['id'], 'message' => null,
            'completed_steps' => count(self::SetupSteps), 'processing' => false,
        ]);
    }

    private function verifyExistingExercise(NetworkTest $test, DropboxConnection $connection, array $folder, string $conflict): void
    {
        $work = $test->teachingCourseWork;
        abort_unless($work && (int) $work->teaching_course_id === (int) $test->teaching_course_id && $this->isPrivateFolder($folder),
            409, $conflict);
        $dates = app(TeachingAssessmentTargetGuard::class)->dates($work);
        abort_unless(count($dates) === 1, 409, $conflict);
        $links = app(DropboxModuleLinks::class);
        $direct = TeachingWorkDropboxFolder::query()->where('teaching_course_work_id', $work->id)->get();
        abort_if($direct->contains(fn (TeachingWorkDropboxFolder $link): bool => $link->dropbox_connection_id !== $connection->id
            || $link->folder_id !== $folder['id'])
            || TeachingWorkDropboxFolder::query()->where('folder_id', $folder['id'])->where('teaching_course_work_id', '!=', $work->id)->exists()
            || NetworkTest::query()->whereKeyNot($test->id)->where(fn ($query) => $query
                ->where('dropbox_setup->folder_id', $folder['id'])->orWhere('dropbox_setup->stage_id', $folder['id']))->exists(),
            409, $conflict);
        $link = $links->current($work) ?? $direct->first();
        abort_unless($link, 409, $conflict);
        try {
            $verified = $links->verifiedExerciseStatus($connection, $work, $link, $dates[0]);
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 409) {
                throw $exception;
            }
            abort(409, $conflict);
        }
        abort_unless($verified['folder']['id'] === $folder['id'], 409, $conflict);
    }

    private function ensureAssessmentPdf(NetworkTest $test, DropboxConnection $connection, array $folder): void
    {
        $filename = NetworkTestAssessmentPdf::FILENAME;
        $bytes = $this->assessmentPdf->render($test);
        $stored = $this->dropbox->readExerciseDocument($connection, $folder['id'], $filename);
        if ($stored === null) {
            try {
                $this->dropbox->writeExerciseDocument($connection, $folder['id'], $filename, $bytes, null, $folder['path_lower']);
            } catch (DropboxExerciseRequestFailed $exception) {
                $stored = $this->dropbox->readExerciseDocument($connection, $folder['id'], $filename);
                if ($stored === null) {
                    throw $exception;
                }
            }
            $stored ??= $this->dropbox->readExerciseDocument($connection, $folder['id'], $filename);
        }
        if ($stored === null) {
            throw new DropboxExerciseRequestFailed('document_metadata', 'malformed_response');
        }
        abort_unless(hash_equals(hash('sha256', $bytes), hash('sha256', $stored['contents'])), 409,
            'Die vorhandene Beurteilung.pdf weicht von der Testkonfiguration ab. Ihr Inhalt bleibt erhalten.');
    }

    private function ensureChild(DropboxConnection $connection, array $parent, string $name): array
    {
        $child = $this->dropbox->findExerciseChildFolder($connection, $parent, $name)
            ?? $this->dropbox->createExerciseChildFolder($connection, $parent['id'], $name, $parent['path_lower']);
        abort_unless($this->isPrivateFolder($child), 409, 'Ein erforderlicher Dropbox-Ordner ist geteilt.');

        return $child;
    }
}
