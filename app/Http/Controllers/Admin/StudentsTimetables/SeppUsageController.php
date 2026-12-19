<?php

namespace App\Http\Controllers\Admin\StudentsTimetables;

use App\Http\Controllers\Controller;
use App\Services\StudentsTimetables\SeppUsage;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class SeppUsageController extends Controller
{
    public function teacherClick(Request $request, SeppUsage $usage): Response
    {
        return $this->recordClick($request, $usage, 'teacher', SeppUsage::TEACHER_CLICKS);
    }

    public function studentClick(Request $request, SeppUsage $usage): Response
    {
        return $this->recordClick($request, $usage, 'student', SeppUsage::STUDENT_CLICKS);
    }

    public function index(Request $request, SeppUsage $usage): JsonResponse
    {
        abort_unless($usage->isDirectSession($request), 403);

        $filters = $request->validate([
            'view' => ['sometimes', Rule::in(['summary', 'people', 'actions'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'until' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
            'search' => ['nullable', 'string', 'max:80'],
            'user_id' => ['sometimes', 'integer', 'min:1'],
            'context' => ['required_with:action', Rule::in(['teacher', 'student'])],
            'action' => ['sometimes', Rule::in([
                ...SeppUsage::TEACHER_CLICKS, ...SeppUsage::STUDENT_CLICKS, 'login', 'manual_saved',
            ])],
        ]);
        $schoolId = $request->user()->school_id;
        $events = DB::table('sepp_usage_events as events')
            ->join('users', 'users.id', '=', 'events.user_id')
            ->where('events.school_id', $schoolId)
            ->where('users.school_id', $schoolId);

        if (isset($filters['from'])) {
            $events->where('events.occurred_at', '>=', Carbon::parse($filters['from'], 'Europe/Vienna')->utc());
        }
        if (isset($filters['until'])) {
            $events->where('events.occurred_at', '<', Carbon::parse($filters['until'], 'Europe/Vienna')->addDay()->utc());
        }
        foreach (['user_id', 'context', 'action'] as $filter) {
            if (isset($filters[$filter])) {
                $events->where('events.'.$filter, $filters[$filter]);
            }
        }
        $this->applySearch($events, $filters['search'] ?? '');

        if (($filters['view'] ?? null) === 'summary') {
            return response()->json(['data' => $this->summary($events)])->header('Cache-Control', 'private, no-store');
        }

        $account = null;
        if (isset($filters['user_id'], $filters['action'])) {
            $page = $events
                ->orderByDesc('events.occurred_at')
                ->orderByDesc('events.id')
                ->paginate(25, ['events.occurred_at', 'users.first_name', 'users.last_name']);
            $sample = $page->items()[0] ?? null;
            $account = $sample ? trim($sample->first_name.' '.$sample->last_name) : null;
            $page->through(fn (object $event): string => Carbon::parse($event->occurred_at, 'UTC')->toIso8601String());
        } else {
            $view = $filters['view'] ?? null;
            $accountColumns = ['events.user_id', 'users.first_name', 'users.last_name'];
            $actionColumns = ['events.context', 'events.action'];
            $columns = match ($view) {
                'people' => $accountColumns,
                'actions' => $actionColumns,
                default => [...$accountColumns, ...$actionColumns],
            };
            if ($view !== 'actions') {
                $events->orderBy('users.last_name')->orderBy('users.first_name')->orderBy('events.user_id');
            }
            if ($view !== 'people') {
                $events->orderBy('events.context')->orderBy('events.action');
            }
            $page = $events->select($columns)
                ->selectRaw('count(*) as total')
                ->groupBy($columns)
                ->paginate(25)
                ->through(fn (object $row): array => [
                    ...($view !== 'actions' ? ['user_id' => $row->user_id, 'name' => trim($row->first_name.' '.$row->last_name)] : []),
                    ...($view !== 'people' ? ['context' => $row->context, 'action' => $row->action] : []),
                    'total' => (int) $row->total,
                ]);
        }

        return response()->json([
            'data' => $page->items(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            ...($account !== null ? ['account_name' => $account] : []),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function applySearch(Builder $events, string $search): void
    {
        $terms = preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($terms ?: [] as $term) {
            $events->where(function (Builder $query) use ($term): void {
                if (ctype_digit($term)) {
                    $query->where('users.id', (int) $term);

                    return;
                }

                $query->whereLike('users.first_name', '%'.$term.'%')
                    ->orWhereLike('users.last_name', '%'.$term.'%');
            });
        }
    }

    /** @return array<string, array{events: int, users: int, entries: int, logins: int, manual_saves: int}> */
    private function summary(Builder $events): array
    {
        $counts = $events->select('events.context')
            ->selectRaw('count(*) as events')
            ->selectRaw('count(distinct case when events.action <> ? then events.user_id end) as users', ['login'])
            ->selectRaw('count(case when events.action = ? then 1 end) as entries', ['entry'])
            ->selectRaw('count(case when events.action = ? then 1 end) as logins', ['login'])
            ->selectRaw('count(case when events.action = ? then 1 end) as manual_saves', ['manual_saved'])
            ->groupBy('events.context')
            ->get()
            ->keyBy('context');

        $summary = [];
        foreach (['teacher', 'student'] as $context) {
            $row = $counts->get($context);
            $summary[$context] = [
                'events' => (int) ($row?->events ?? 0),
                'users' => (int) ($row?->users ?? 0),
                'entries' => (int) ($row?->entries ?? 0),
                'logins' => (int) ($row?->logins ?? 0),
                'manual_saves' => (int) ($row?->manual_saves ?? 0),
            ];
        }

        return $summary;
    }

    /** @param list<string> $actions */
    private function recordClick(Request $request, SeppUsage $usage, string $context, array $actions): Response
    {
        $data = $request->validate([
            'action' => ['required', Rule::in($actions)],
            'request_id' => ['required', 'uuid'],
        ]);
        $usage->record($request->user(), $request, $context, $data['action'], strtolower($data['request_id']));

        return response()->noContent();
    }
}
