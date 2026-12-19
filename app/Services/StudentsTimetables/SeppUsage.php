<?php

namespace App\Services\StudentsTimetables;

use App\Models\User;
use App\Services\HopperAuthentication;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Lab404\Impersonate\Services\ImpersonateManager;
use Throwable;

class SeppUsage
{
    public const TEACHER_CLICKS = [
        'entry', 'student_selected', 'create_timetable', 'manual_timetable',
        'without_student', 'without_student_continue', 'availability',
    ];

    public const STUDENT_CLICKS = ['entry', 'empty_timetable', 'personal_timetable', 'published_timetable'];

    public function isDirectSession(Request $request): bool
    {
        return $request->hasSession()
            && ! $request->bearerToken()
            && ! app(ImpersonateManager::class)->isImpersonating()
            && ! app(HopperAuthentication::class)->hasLinkedSwitch($request->session());
    }

    public function recordSchooltoolLogin(User $user, Request $request): void
    {
        if ($user->hasAnyRole(['teacher', 'studentstimetables_admin', 'studentstimetables_moderator'])) {
            $this->record($user, $request, 'teacher', 'login');
        }
    }

    public function record(User $user, Request $request, string $context, string $action, ?string $requestId = null): void
    {
        if (! $user->school_id || ! $this->isDirectSession($request)) {
            return;
        }

        $event = [
            'school_id' => $user->school_id,
            'user_id' => $user->id,
            'context' => $context,
            'action' => $action,
            'occurred_at' => now('UTC'),
            'request_id' => $requestId,
        ];

        try {
            if ($requestId === null) {
                DB::table('sepp_usage_events')->insert($event);
            } else {
                DB::table('sepp_usage_events')->upsert([$event], ['user_id', 'request_id'], ['request_id']);
            }
        } catch (Throwable $error) {
            Log::warning('A SEPP usage event could not be recorded.', ['exception_type' => $error::class]);
        }
    }
}
