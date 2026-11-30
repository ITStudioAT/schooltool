<?php

namespace App\Services;

use App\Models\NetworkDeviceAnswerKey;
use App\Models\NetworkTest;
use App\Models\NetworkTestAccessWindow;
use App\Models\NetworkTestAttempt;
use App\Models\NetworkTestQuestion;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseWork;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class NetworkTestService
{
    public function __construct(private NetworkTestAssignments $assignments) {}

    public function create(User $owner, TeachingCourse $course, array $input): NetworkTest
    {
        $data = Validator::make($input + ['room_plan_mode' => 'fixed'], [
            'title' => ['required', 'string', 'max:120'],
            'room_plan_mode' => ['required', Rule::in(['fixed', 'random'])],
            'room_plan' => ['exclude_if:room_plan_mode,random', 'required', 'integer', Rule::in(array_column($this->roomPlans(), 'id'))],
            'question_counts' => ['required', 'array:device,additional'],
            'question_counts.device' => ['required', 'integer', 'min:0'],
            'question_counts.additional' => ['required', 'integer', 'min:0'],
            'points' => ['required', 'array:build,device,additional'],
            'points.build' => ['required', 'numeric', 'min:0', 'max:10000'],
            'points.device' => ['required', 'numeric', 'min:0', 'max:10000'],
            'points.additional' => ['required', 'numeric', 'min:0', 'max:10000'],
        ] + $this->timingRules())->validate();

        $pools = $this->pools($owner, includeReferenceAnswers: true);
        $counts = array_map('intval', $data['question_counts']);
        $points = array_map('floatval', $data['points']);
        $errors = [];
        foreach ($pools as $name => $pool) {
            if ($counts[$name] > count($pool)) {
                $errors["question_counts.$name"] = 'Für diesen Teil sind höchstens '.count($pool).' Fragen verfügbar.';
            }
            if ($counts[$name] === 0 && $points[$name] > 0) {
                $errors["points.$name"] = 'Wähle mindestens eine Frage, um Punkte für diesen Teil festzulegen.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $timing = $this->timingAttributes($data, now()->timestamp);

        return DB::transaction(function () use ($owner, $course, $data, $pools, $counts, $points, $timing): NetworkTest {
            $test = NetworkTest::query()->create([
                'teaching_course_id' => $course->id, 'owner_id' => $owner->id, 'title' => $data['title'],
                'room_plan' => $data['room_plan'] ?? 1, 'room_plan_mode' => $data['room_plan_mode'],
                'question_pools' => $pools, 'question_counts' => $counts, 'points' => $points,
            ] + $timing);
            app(NetworkTestDropboxFolders::class)->queueNew($test);

            return $test;
        }, 3);
    }

    public function updateTiming(NetworkTest $test, array $input): NetworkTest
    {
        return DB::transaction(function () use ($test, $input): NetworkTest {
            $locked = NetworkTest::query()->lockForUpdate()->findOrFail($test->id);
            $now = now()->timestamp;
            abort_if($locked->teaching_course_work_id === null, 404);
            $locked->assertPrepared();
            abort_unless(in_array($locked->statusAt($now), ['waiting', 'scheduled'], true), 409,
                'Der Test hat bereits begonnen. Start und Dauer können nicht mehr geändert werden.');

            $data = Validator::make($input, $this->timingRules() + [
                'clock_version' => ['required', 'integer', 'min:0', 'max:4294967295'],
            ])->validate();
            abort_unless($locked->clock_version === (int) $data['clock_version'], 409,
                'Die Starteinstellungen wurden zwischenzeitlich geändert. Öffne sie erneut.');

            $locked->fill($this->timingAttributes($data, $now));
            if ($locked->isDirty()) {
                $locked->forceFill(['clock_version' => $locked->clock_version + 1])->save();
            }

            return $locked;
        }, 3);
    }

    public function reopeningOptions(NetworkTest $test): array
    {
        $test->assertWorkTestStarted();
        $now = now()->timestamp;
        abort_unless($test->statusAt($now) === 'ended', 409, 'Der gemeinsame Test muss beendet sein.');
        $candidates = $this->reopeningCandidates($test, $now);
        $participants = $candidates->map(fn (array $candidate): array => [
            'id' => $candidate['student']->id,
            'student_name' => $this->reopeningParticipantName($candidate['student']),
            'status' => $candidate['status'],
            'window' => $candidate['window'],
        ])->sortBy('student_name', SORT_NATURAL | SORT_FLAG_CASE)->values();
        $attempts = $candidates->whereNotNull('attempt')->map(fn (array $candidate): array => $this->reopeningOption($candidate['attempt'], $now) + [
            'student_name' => $this->reopeningParticipantName($candidate['student']),
        ])->sortBy('student_name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        return [
            'participants' => $participants, 'attempts' => $attempts, 'timezone' => config('app.timezone'),
            'version' => $this->reopeningVersion($test, $candidates),
        ];
    }

    public function updateParticipantReopenings(NetworkTest $test, array $input, bool $start): array
    {
        $data = Validator::make($input, [
            'scope' => ['required', Rule::in(['all', 'selected'])],
            'student_ids' => ['required_if:scope,selected', 'prohibited_if:scope,all', 'array', 'list', 'min:1'],
            'student_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'version' => ['required', 'string', 'size:64', 'alpha_num:ascii'],
        ] + ($start ? [] : $this->timingRules()))->validate();

        return DB::transaction(function () use ($test, $data, $start): array {
            $locked = NetworkTest::query()->lockForUpdate()->findOrFail($test->id);
            $locked->assertWorkTestStarted();
            $now = now()->timestamp;
            abort_unless($locked->statusAt($now) === 'ended', 409, 'Der gemeinsame Test muss beendet sein.');
            $candidates = $this->reopeningCandidates($locked, $now);
            abort_unless(hash_equals($this->reopeningVersion($locked, $candidates), $data['version']), 409,
                'Die persönlichen Freigaben haben sich geändert. Prüfe die aktuelle Liste.');

            $eligible = $candidates->filter(fn (array $candidate): bool => $start
                ? $candidate['status'] === 'waiting' : $candidate['status'] !== 'running');
            $ids = $data['scope'] === 'all' ? $eligible->keys()->all() : array_map('intval', $data['student_ids']);
            if ($ids === [] || array_diff($ids, $eligible->keys()->all()) !== []) {
                throw ValidationException::withMessages(['student_ids' => $start
                    ? 'Wähle berechtigte Personen mit ausstehendem manuellem Start.'
                    : 'Wähle berechtigte Personen ohne laufende persönliche Freigabe.']);
            }

            $timing = $start ? null : $this->timingAttributes($data, $now);
            $windows = collect();
            foreach ($ids as $studentId) {
                $candidate = $eligible->get($studentId);
                $attempt = $candidate['attempt'];
                if ($attempt !== null) {
                    if ($start) {
                        $this->startAttemptReopening($attempt, $now);
                    } else {
                        $this->configureAttemptReopening($locked, $attempt, $timing, $now);
                    }
                    $windows->push($attempt->reopeningWindow());

                    continue;
                }

                $access = $locked->accessWindows()->updateOrCreate(
                    ['student_id' => $studentId],
                    $timing ?? $this->manualReopeningTiming($candidate['window']['duration_minutes'], $now),
                );
                $windows->push($access->window());
            }

            $first = $windows->first();

            return [
                'count' => count($ids),
                'status' => $start ? 'running' : ($timing['start_mode'] === 'manual' ? 'waiting' : 'scheduled'),
                'window' => $windows->every(fn (array $window): bool => $window === $first) ? $first : null,
            ];
        }, 3);
    }

    private function reopeningCandidates(NetworkTest $test, int $now): Collection
    {
        $students = $this->participants($test, $test->teachingCourse)->sortKeys();
        $attempts = $test->attempts()->whereIn('student_id', $students->keys())
            ->get(['id', 'student_id', 'revision', 'completed_at', 'completion_reason', 'reopening', 'reopened_starts_at', 'reopened_ends_at'])
            ->keyBy('student_id');
        $windows = $test->accessWindows()->whereIn('student_id', $students->keys())->get()->keyBy('student_id');

        return $students->map(function (User $student) use ($attempts, $windows, $now): array {
            $attempt = $attempts->get($student->id);
            $access = $attempt === null ? $windows->get($student->id) : null;

            return [
                'student' => $student, 'attempt' => $attempt,
                'status' => $attempt?->reopeningStatusAt($now) ?? $access?->statusAt($now),
                'window' => $attempt?->reopeningWindow() ?? $access?->window(),
            ];
        });
    }

    private function reopeningVersion(NetworkTest $test, Collection $candidates): string
    {
        $state = $candidates->map(fn (array $candidate): array => [
            $candidate['attempt']?->id,
            $candidate['status'] === 'running' ? null : $candidate['attempt']?->revision,
            $candidate['status'], $candidate['window'],
        ]);

        return hash('sha256', json_encode([$test->id, $state->all()], JSON_THROW_ON_ERROR));
    }

    private function reopeningParticipantName(User $student): string
    {
        $name = implode(', ', array_filter([trim((string) $student->last_name), trim((string) $student->first_name)]));

        return $name ?: 'Name nicht hinterlegt';
    }

    public function configureReopening(NetworkTest $test, int $attemptId, array $input): array
    {
        return $this->changeReopening($test, $attemptId, function (NetworkTestAttempt $attempt, NetworkTest $test, int $now) use ($input): void {
            $data = Validator::make($input, $this->timingRules() + [
                'revision' => ['required', 'integer', 'min:0', 'max:4294967295'],
            ])->validate();
            $this->checkReopeningRevision($attempt, (int) $data['revision']);
            abort_if($attempt->reopeningStatusAt($now) === 'running', 409, 'Das persönliche Zeitfenster läuft bereits.');
            $this->configureAttemptReopening($test, $attempt, $this->timingAttributes($data, $now), $now);
        });
    }

    private function configureAttemptReopening(NetworkTest $test, NetworkTestAttempt $attempt, array $timing, int $now): void
    {
        $previous = $attempt->reviewCompletion($test, $now);
        $previousWindow = match ($attempt->reopeningStatusAt($now)) {
            'waiting', 'scheduled' => $attempt->reopening['previous_window'],
            'ended' => $attempt->reopeningWindow(),
            default => null,
        };

        $attempt->forceFill([
            'reopening' => [
                'start_mode' => $timing['start_mode'],
                'duration_minutes' => $timing['duration_minutes'],
                'previous_completed_at' => CarbonImmutable::parse($previous['completed_at'])->timestamp,
                'previous_completion_reason' => $previous['completion_reason'],
                'previous_window' => $previousWindow,
            ],
            'reopened_starts_at' => $timing['starts_at'],
            'reopened_ends_at' => $timing['ends_at'],
            'completed_at' => null,
            'completion_reason' => null,
            'revision' => $attempt->revision + 1,
        ])->save();
    }

    public function startReopening(NetworkTest $test, int $attemptId, int $revision): array
    {
        return $this->changeReopening($test, $attemptId, function (NetworkTestAttempt $attempt, NetworkTest $test, int $now) use ($revision): void {
            $this->checkReopeningRevision($attempt, $revision);
            abort_unless($attempt->reopeningStatusAt($now) === 'waiting' && $attempt->reopening['start_mode'] === 'manual',
                409, 'Für diesen Versuch wartet kein manueller Start.');
            $this->startAttemptReopening($attempt, $now);
        });
    }

    private function startAttemptReopening(NetworkTestAttempt $attempt, int $now): void
    {
        $timing = $this->manualReopeningTiming($attempt->reopening['duration_minutes'], $now);
        $attempt->forceFill([
            'reopened_starts_at' => $timing['starts_at'],
            'reopened_ends_at' => $timing['ends_at'],
            'revision' => $attempt->revision + 1,
        ])->save();
    }

    private function manualReopeningTiming(int $duration, int $now): array
    {
        return ['start_mode' => 'manual', 'duration_minutes' => $duration, 'starts_at' => $now, 'ends_at' => $now + 60 * $duration];
    }

    private function changeReopening(NetworkTest $test, int $attemptId, callable $change): array
    {
        return DB::transaction(function () use ($test, $attemptId, $change): array {
            $locked = NetworkTest::query()->lockForUpdate()->findOrFail($test->id);
            $locked->assertWorkTestStarted();
            $attempt = $locked->attempts()->lockForUpdate()->findOrFail($attemptId);
            abort_unless($this->participants($locked, $locked->teachingCourse)->has($attempt->student_id), 404);
            $now = now()->timestamp;
            abort_unless($locked->statusAt($now) === 'ended', 409, 'Der gemeinsame Test muss beendet sein.');
            $change($attempt, $locked, $now);

            return $this->reopeningOption($attempt, $now);
        }, 3);
    }

    private function checkReopeningRevision(NetworkTestAttempt $attempt, int $revision): void
    {
        abort_unless($attempt->revision === $revision, 409, 'Der Versuch wurde zwischenzeitlich geändert.');
    }

    public function reopeningOption(NetworkTestAttempt $attempt, int $now): array
    {
        return [
            'id' => $attempt->id,
            'revision' => $attempt->revision,
            'status' => $attempt->reopeningStatusAt($now),
            'window' => $attempt->reopeningWindow(),
        ];
    }

    private function timingRules(): array
    {
        return [
            'start_mode' => ['required', Rule::in(['manual', 'scheduled'])],
            'scheduled_start' => ['exclude_unless:start_mode,scheduled', 'required', 'date_format:Y-m-d\TH:i'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
        ];
    }

    private function timingAttributes(array $data, int $now): array
    {
        $start = null;
        if ($data['start_mode'] === 'scheduled') {
            $start = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $data['scheduled_start'], config('app.timezone'));
            if ($start->format('Y-m-d\TH:i') !== $data['scheduled_start'] || $start->timestamp <= $now) {
                throw ValidationException::withMessages(['scheduled_start' => 'Wähle einen gültigen Starttermin in der Zukunft.']);
            }
        }

        return [
            'start_mode' => $data['start_mode'], 'duration_minutes' => (int) $data['duration_minutes'],
            'starts_at' => $start?->timestamp, 'ends_at' => $start === null ? null : $start->timestamp + 60 * $data['duration_minutes'],
        ];
    }

    /** @return Builder<NetworkTest> */
    public function unlinkedForCourse(TeachingCourse $course): Builder
    {
        return NetworkTest::query()->whereBelongsTo($course)->where('owner_id', $course->user_id)
            ->whereNull('teaching_course_work_id')->whereNull('work_student_ids')->doesntHave('attempts')
            ->where(fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '>', now()->timestamp));
    }

    public function attachToWork(TeachingCourseWork $work, array $selection): void
    {
        $course = $work->teachingCourse;
        $owner = $this->courseOwner($course);
        abort_unless($owner, 422, 'Für diesen Kurs ist kein aktives Konto zur Testanlage zugeordnet.');

        $students = $work->groups
            ? app(TeachingWorkStudentDistribution::class)->verifiedMcGroupAccounts($work, 'all', true)
            : null;
        $test = $selection['kind'] === 'network_new'
            ? $this->create($owner, $course, $selection['network'])
            : $this->unlinkedForCourse($course)->lockForUpdate()->find($selection['id']);
        abort_unless($test && in_array($test->statusAt(now()->timestamp), ['waiting', 'scheduled'], true), 422,
            'Der Netzwerktest ist bereits angelaufen, gebunden oder gehört zu einem anderen Kurs.');
        $test->update(['teaching_course_work_id' => $work->id, 'work_student_ids' => $students]);
        if ($selection['kind'] === 'network_existing') {
            app(NetworkTestDropboxFolders::class)->prepareLinkedTest($test);
        } else {
            $test->forceFill(['dropbox_setup' => array_replace($test->dropbox_setup, ['required_for_work' => true])])->save();
        }
    }

    public function courseOwner(TeachingCourse $course): ?User
    {
        $owner = $course->user;

        return $owner?->is_active && (int) $owner->school_id === (int) $course->school_id
            && (int) $owner->schoolyear_id === (int) $course->schoolyear_id ? $owner : null;
    }

    /** @return Collection<int, User> */
    public function participants(NetworkTest $test, TeachingCourse $course): Collection
    {
        $members = $course->teachingCourseStudents()->whereNull('canceled_at')->with(['user.roles', 'import116.user.roles'])->get();
        $students = collect();
        foreach ($members as $member) {
            $import = $member->import116;
            $validImport = $import && (int) $import->school_id === (int) $course->school_id
                && (int) $import->schoolyear_id === (int) $course->schoolyear_id;
            $student = $member->user ?? ($validImport ? $import->user : null);
            if (! $student || (int) $student->school_id !== (int) $course->school_id
                || ($student->is_active !== null && ! $student->is_active) || ! $student->hasRole('student', 'web')
                || ($test->work_student_ids !== null && ! in_array((int) $student->id, $test->work_student_ids, true))) {
                continue;
            }
            $students->put($student->id, $student);
        }

        return $students;
    }

    public function roomPlans(): array
    {
        return json_decode(file_get_contents(resource_path('js/pages/admin/teachingTools/networkRoomPlanCatalog.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public function pools(User $teacher, bool $includeReferenceAnswers = false): array
    {
        NetworkDeviceAnswerKey::initializeQuestionsForSchool((int) $teacher->school_id);
        $columns = $includeReferenceAnswers ? ['id', 'question', 'answer'] : ['id', 'question'];

        return [
            'device' => NetworkTestQuestion::query()->forPool($teacher, true)->orderBy('id')->get($columns)->toArray(),
            'additional' => NetworkTestQuestion::query()->forPool($teacher, false)->orderBy('id')->get($columns)->toArray(),
        ];
    }

    public function start(NetworkTest $test): NetworkTest
    {
        return DB::transaction(function () use ($test): NetworkTest {
            $locked = NetworkTest::query()->lockForUpdate()->findOrFail($test->id);
            $locked->assertPrepared();
            abort_unless($locked->start_mode === 'manual', 409, 'Dieser Test startet zum geplanten Termin.');
            abort_if($locked->statusAt(now()->timestamp) === 'ended', 409, 'Dieser Test ist bereits beendet.');
            if ($locked->starts_at === null) {
                $start = now()->timestamp;
                $locked->update(['starts_at' => $start, 'ends_at' => $start + 60 * $locked->duration_minutes]);
            }

            return $locked;
        }, 3);
    }

    public function setPaused(NetworkTest $test, bool $pause, int $version): NetworkTest
    {
        return DB::transaction(function () use ($test, $pause, $version): NetworkTest {
            $locked = NetworkTest::query()->lockForUpdate()->findOrFail($test->id);
            $locked->assertPrepared();
            $now = now()->timestamp;
            $status = $locked->statusAt($now);
            abort_unless(in_array($status, ['running', 'paused'], true), 409, 'Dieser Test ist nicht mehr offen.');
            if ($locked->clock_version === $version + 1 && $status === ($pause ? 'paused' : 'running')) {
                return $locked;
            }
            abort_unless($locked->clock_version === $version, 409, 'Der Teststatus wurde zwischenzeitlich geändert.');
            abort_unless($status === ($pause ? 'running' : 'paused'), 409, 'Die Aktion passt nicht zum aktuellen Teststatus.');

            $changes = ['paused_at' => $pause ? $now : null, 'clock_version' => $version + 1];
            if (! $pause) {
                $changes['ends_at'] = $now + $locked->remainingAt($now);
            }
            $locked->forceFill($changes)->save();

            return $locked;
        }, 3);
    }

    public function stop(NetworkTest $test): NetworkTest
    {
        return DB::transaction(function () use ($test): NetworkTest {
            $locked = NetworkTest::query()->lockForUpdate()->findOrFail($test->id);
            $locked->assertPrepared();
            if ($locked->stopped_at !== null) {
                return $locked;
            }
            $now = now()->timestamp;
            abort_unless(in_array($locked->statusAt($now), ['running', 'paused'], true), 409, 'Nur ein gestarteter, offener Test kann beendet werden.');

            $locked->forceFill(['stopped_at' => $now, 'paused_at' => null, 'clock_version' => $locked->clock_version + 1])->save();
            $this->finishOpenAttempts($locked, $now, 'stopped');

            return $locked;
        }, 3);
    }

    public function open(NetworkTest $test, User $student): array
    {
        return DB::transaction(function () use ($test, $student): array {
            $locked = NetworkTest::query()->lockForUpdate()->findOrFail($test->id);
            $locked->assertPrepared();
            $now = now()->timestamp;
            abort_if($locked->work_student_ids !== null && ! in_array((int) $student->id, $locked->work_student_ids, true), 403);
            $attempt = $locked->attempts()->where('student_id', $student->id)->lockForUpdate()->first();
            $access = $attempt === null ? $locked->accessWindows()->where('student_id', $student->id)->first() : null;
            $reopeningStatus = $attempt?->reopeningStatusAt($now) ?? $access?->statusAt($now);
            $status = $reopeningStatus ?? $locked->statusAt($now);
            abort_if($reopeningStatus === null && in_array($status, ['waiting', 'scheduled'], true), 409, 'Der Test hat noch nicht begonnen.');
            if ($status === 'ended') {
                abort_unless($attempt, 409, $locked->stopped_at !== null ? 'Der Test wurde beendet.' : 'Die Bearbeitungszeit ist abgelaufen.');
                if ($attempt->completed_at === null) {
                    $attempt->complete($attempt->reopened_ends_at ?? $locked->effectiveEnd(),
                        $reopeningStatus === null && $locked->stopped_at !== null ? 'stopped' : 'timeout');
                }
            }

            if ($attempt === null) {
                if ($status !== 'running') {
                    return $this->studentState($locked, null, $access) + ['attempt_available' => false];
                }
                $attempt = $locked->attempts()->make([
                    'student_id' => $student->id, 'questions' => $this->assignments->make($locked), 'answers' => [],
                    'room_layout' => $locked->room_plan_mode === 'random' ? $this->assignments->roomLayout() : null,
                ]);
                if ($access !== null) {
                    $attempt->forceFill([
                        'reopening' => ['start_mode' => $access->start_mode, 'duration_minutes' => $access->duration_minutes,
                            'previous_completed_at' => null, 'previous_completion_reason' => null, 'previous_window' => null],
                        'reopened_starts_at' => $access->starts_at, 'reopened_ends_at' => $access->ends_at,
                    ]);
                }
                $attempt->save();
            }

            return $this->attemptData($locked, $attempt);
        }, 3);
    }

    public function save(NetworkTest $test, User $student, array $draft, bool $submit): array
    {
        return DB::transaction(function () use ($test, $student, $draft, $submit): array {
            $locked = NetworkTest::query()->lockForUpdate()->findOrFail($test->id);
            $locked->assertPrepared();
            $attempt = $locked->attempts()->where('student_id', $student->id)->lockForUpdate()->firstOrFail();
            $now = now()->timestamp;
            $status = $attempt->reopeningStatusAt($now) ?? $locked->statusAt($now);
            abort_if($status === 'paused', 409, 'Der Test ist pausiert.');
            abort_if(in_array($status, ['waiting', 'scheduled'], true), 409, 'Die Bearbeitungszeit hat noch nicht begonnen.');
            abort_if($attempt->completed_at !== null || $status !== 'running', 409, 'Die Bearbeitungszeit ist beendet.');
            abort_unless($locked->clock_version === (int) ($draft['clock_version'] ?? 0), 409, 'Die Testzeit wurde geändert.');
            abort_unless($attempt->revision === (int) $draft['revision'], 409, 'Der gespeicherte Stand wurde geändert.');

            $questionIds = array_merge(array_column($attempt->questions['device'], 'id'), array_column($attempt->questions['additional'], 'id'));
            if (array_diff(array_column($draft['answers'], 'question_id'), $questionIds) !== []) {
                throw ValidationException::withMessages(['answers' => 'Mindestens eine Antwort gehört nicht zu diesem Versuch.']);
            }

            $attempt->fill([
                'answers' => $draft['answers'],
                'room_plan_state' => $draft['room_plan_state'],
                'revision' => $attempt->revision + 1,
            ]);
            if ($submit) {
                $attempt->complete($now, 'submitted');
            } else {
                $attempt->save();
            }

            return $this->attemptData($locked, $attempt);
        }, 3);
    }

    public function finalizeExpired(): void
    {
        $now = now()->timestamp;
        NetworkTest::query()->select('id')->whereNull('paused_at')->whereNull('stopped_at')->where('ends_at', '<=', $now)
            ->whereHas('attempts', fn (Builder $attempts) => $attempts->whereNull('completed_at')->whereNull('reopening'))
            ->eachById(function (NetworkTest $candidate) use ($now): void {
                DB::transaction(function () use ($candidate, $now): void {
                    $test = NetworkTest::query()->lockForUpdate()->find($candidate->id);
                    if ($test && $test->stopped_at === null && $test->statusAt($now) === 'ended') {
                        $this->finishOpenAttempts($test, $test->ends_at, 'timeout');
                    }
                }, 3);
            });

        NetworkTestAttempt::query()->select(['id', 'network_test_id'])->whereNull('completed_at')
            ->where('reopened_ends_at', '<=', $now)->eachById(function (NetworkTestAttempt $candidate) use ($now): void {
                DB::transaction(function () use ($candidate, $now): void {
                    $test = NetworkTest::query()->lockForUpdate()->find($candidate->network_test_id);
                    $attempt = $test?->attempts()->lockForUpdate()->find($candidate->id);
                    if ($attempt?->completed_at === null && $attempt?->reopeningStatusAt($now) === 'ended') {
                        $attempt->complete($attempt->reopened_ends_at, 'timeout');
                    }
                }, 3);
            });
    }

    private function finishOpenAttempts(NetworkTest $test, int $completedAt, string $reason): void
    {
        $test->attempts()->whereNull('completed_at')->whereNull('reopening')
            ->update(['completed_at' => $completedAt, 'completion_reason' => $reason]);
    }

    public function summary(NetworkTest $test, int $timestamp): array
    {
        return [
            'id' => $test->id, 'title' => $test->title, 'room_plan' => $test->room_plan, 'points' => $test->points,
            'room_plan_mode' => $test->room_plan_mode, 'work_id' => $test->teaching_course_work_id,
            'question_counts' => $test->question_counts, 'duration_minutes' => $test->duration_minutes, 'start_mode' => $test->start_mode,
            'starts_at' => NetworkTest::displayTime($test->starts_at), 'ends_at' => NetworkTest::displayTime($test->effectiveEnd()),
            'status' => $test->statusAt($timestamp), 'clock_version' => $test->clock_version,
            'paused_at' => NetworkTest::displayTime($test->paused_at), 'stopped_at' => NetworkTest::displayTime($test->stopped_at),
            'remaining_seconds' => $test->remainingAt($timestamp),
        ];
    }

    public function teacherSummary(NetworkTest $test, int $timestamp): array
    {
        $folder = NetworkTestDropboxFolders::summary($test);

        return $this->summary($test, $timestamp) + ($folder === null ? [] : ['dropbox_folder' => $folder])
            + ['preparation_blocked' => $test->preparationBlocked($timestamp)]
            + (NetworkTestDropboxFolders::hasAssessmentBinding($test) ? ['assessment_dropbox' => true] : []);
    }

    public function attemptData(NetworkTest $test, NetworkTestAttempt $attempt): array
    {
        return $this->studentState($test, $attempt) + [
            'questions' => $attempt->questions, 'answers' => $attempt->answers, 'room_plan_state' => $attempt->room_plan_state,
            'room_layout' => $attempt->room_layout,
            'revision' => $attempt->revision, 'saved_at' => $attempt->updated_at?->toISOString(),
        ];
    }

    public function studentState(NetworkTest $test, ?NetworkTestAttempt $attempt, ?NetworkTestAccessWindow $access = null): array
    {
        $now = now();

        $summary = $this->summary($test, $now->timestamp);
        $window = $attempt === null ? $access?->window() : $attempt->reopeningWindow();
        if ($test->preparationBlocked($now->timestamp)) {
            $summary = array_replace($summary, ['status' => 'waiting', 'starts_at' => null, 'ends_at' => null,
                'paused_at' => null, 'stopped_at' => null, 'remaining_seconds' => null]);
        } elseif ($window !== null) {
            $status = $attempt?->reopeningStatusAt($now->timestamp) ?? $access->statusAt($now->timestamp);
            $summary = array_replace($summary, $window, [
                'status' => $status, 'reopened' => true, 'paused_at' => null, 'stopped_at' => null,
                'remaining_seconds' => match ($status) {
                    'running' => ($attempt?->reopened_ends_at ?? $access->ends_at) - $now->timestamp,
                    'ended' => 0,
                    default => null,
                },
            ]);
        }

        return $summary + [
            'completed_at' => NetworkTest::displayTime($attempt?->completed_at),
            'completion_reason' => $attempt?->completion_reason, 'server_time' => $now->toISOString(),
        ];
    }
}
