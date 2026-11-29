<?php

namespace App\Services;

use App\Models\NetworkDeviceAnswerKey;
use App\Models\NetworkTest;
use App\Models\NetworkTestAttempt;
use App\Models\NetworkTestQuestion;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NetworkTestService
{
    public function roomPlans(): array
    {
        return json_decode(file_get_contents(resource_path('js/pages/admin/teachingTools/networkRoomPlanCatalog.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public function pools(User $teacher): array
    {
        NetworkDeviceAnswerKey::initializeQuestionsForSchool((int) $teacher->school_id);

        return [
            'device' => NetworkTestQuestion::query()->forPool($teacher, true)->orderBy('id')->get(['id', 'question'])->toArray(),
            'additional' => NetworkTestQuestion::query()->forPool($teacher, false)->orderBy('id')->get(['id', 'question'])->toArray(),
        ];
    }

    public function start(NetworkTest $test): NetworkTest
    {
        return DB::transaction(function () use ($test): NetworkTest {
            $locked = NetworkTest::query()->lockForUpdate()->findOrFail($test->id);
            abort_unless($locked->start_mode === 'manual', 409, 'Dieser Test startet zum geplanten Termin.');
            if ($locked->starts_at === null) {
                $start = now()->timestamp;
                $locked->update(['starts_at' => $start, 'ends_at' => $start + 60 * $locked->duration_minutes]);
            }

            return $locked;
        }, 3);
    }

    public function open(NetworkTest $test, User $student): array
    {
        return DB::transaction(function () use ($test, $student): array {
            $locked = NetworkTest::query()->lockForUpdate()->findOrFail($test->id);
            $now = now()->timestamp;
            $status = $locked->statusAt($now);
            abort_if(in_array($status, ['waiting', 'scheduled'], true), 409, 'Der Test hat noch nicht begonnen.');

            $attempt = $locked->attempts()->where('student_id', $student->id)->lockForUpdate()->first();
            if ($status === 'ended') {
                abort_unless($attempt, 409, 'Die Bearbeitungszeit ist abgelaufen.');
                if ($attempt->completed_at === null) {
                    $attempt->complete($locked->ends_at, 'timeout');
                }
            }

            if ($attempt === null) {
                $questions = [];
                foreach ($locked->question_pools as $section => $pool) {
                    $questions[$section] = array_values(Arr::random($pool, $locked->question_counts[$section]));
                }

                $attempt = $locked->attempts()->create(['student_id' => $student->id, 'questions' => $questions, 'answers' => []]);
            }

            return $this->attemptData($locked, $attempt);
        }, 3);
    }

    public function save(NetworkTest $test, User $student, array $draft, bool $submit): array
    {
        return DB::transaction(function () use ($test, $student, $draft, $submit): array {
            $attempt = $test->attempts()->where('student_id', $student->id)->lockForUpdate()->firstOrFail();
            $now = now()->timestamp;
            abort_if($attempt->completed_at !== null || $test->statusAt($now) !== 'running', 409, 'Die Bearbeitungszeit ist beendet.');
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

            return $this->attemptData($test, $attempt);
        }, 3);
    }

    public function finalizeExpired(): void
    {
        NetworkTestAttempt::query()
            ->join('network_tests', 'network_tests.id', '=', 'network_test_attempts.network_test_id')
            ->whereNull('network_test_attempts.completed_at')
            ->where('network_tests.ends_at', '<=', now()->timestamp)
            ->update([
                'network_test_attempts.completed_at' => DB::raw('network_tests.ends_at'),
                'network_test_attempts.completion_reason' => 'timeout',
                'network_test_attempts.updated_at' => now(),
            ]);
    }

    public function summary(NetworkTest $test, int $timestamp): array
    {
        return [
            'id' => $test->id, 'title' => $test->title, 'room_plan' => $test->room_plan, 'points' => $test->points,
            'question_counts' => $test->question_counts, 'duration_minutes' => $test->duration_minutes, 'start_mode' => $test->start_mode,
            'starts_at' => NetworkTest::displayTime($test->starts_at), 'ends_at' => NetworkTest::displayTime($test->ends_at),
            'status' => $test->statusAt($timestamp),
        ];
    }

    public function attemptData(NetworkTest $test, NetworkTestAttempt $attempt): array
    {
        $now = now();

        return $this->summary($test, $now->timestamp) + [
            'questions' => $attempt->questions, 'answers' => $attempt->answers, 'room_plan_state' => $attempt->room_plan_state,
            'revision' => $attempt->revision, 'completed_at' => NetworkTest::displayTime($attempt->completed_at),
            'completion_reason' => $attempt->completion_reason, 'server_time' => $now->toISOString(), 'saved_at' => $attempt->updated_at?->toISOString(),
        ];
    }
}
