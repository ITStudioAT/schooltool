<?php

namespace App\Services;

use App\Jobs\RefreshTeachingWorkResultPostmark;
use App\Models\TeachingCourseWork;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class TeachingWorkResultPostmark
{
    public function __construct(private TeachingCourseWorkEntrySyncService $entries, private TeachingWorkAiExport $export) {}

    public static function binding(string $address, string $stream): string
    {
        return hash_hmac('sha256', strtolower(trim($address))."\n".$stream, (string) config('app.key'));
    }

    public static function tag(string $id): string
    {
        return 'result.'.hash('sha256', $id);
    }

    public function queueDue(): void
    {
        if (! $this->available()) {
            return;
        }
        $this->dispatch($this->accepted()
            ->where('accepted_at', '>=', now()->subDays(2))
            ->where(fn (Builder $q) => $q->whereNull('postmark_status')->orWhere('postmark_status', '!=', 'bounced'))
            ->where(fn (Builder $q) => $q->whereNull('postmark_next_check_at')->orWhere('postmark_next_check_at', '<=', now()))
            ->orderBy('postmark_next_check_at')->orderBy('accepted_at')->limit(40));
    }

    public function queueForWork(TeachingCourseWork $work, ?string $date): void
    {
        if (! $this->available()) {
            return;
        }
        $ids = $this->studentIds($work, $date);
        $revisions = $work->networkTest
            ? collect($ids)->mapWithKeys(fn (int $id): array => [$id => app(NetworkTestAssessmentResults::class)
                ->completedImportReceipt($work->networkTest, $work, $id)])
            : collect($work->status['assessment_json_imports'] ?? [])->keyBy('student_id');
        $query = $this->accepted()->where('work_id', $work->id)->whereIn('student_id', $ids)
            ->whereIn('revision', $revisions->only($ids)->pluck('record_checksum')->filter()->all())
            ->orderBy('postmark_checked_at')->limit(100);
        $this->dispatch($query);
    }

    public function refresh(string $id): void
    {
        if (! $this->available()) {
            return;
        }
        $claim = now();
        $query = $this->accepted()->where('id', $id);
        if (! (clone $query)->where(fn (Builder $q) => $q->whereNull('postmark_checked_at')->orWhere('postmark_checked_at', '<=', $claim->copy()->subSeconds(30)))
            ->update(['postmark_checked_at' => $claim, 'postmark_next_check_at' => $claim->copy()->addMinutes(5)])) {
            return;
        }
        $row = $query->first();
        if (! $row || ! Str::isUuid($row->provider_id)) {
            return;
        }
        try {
            $work = TeachingCourseWork::query()->find($row->work_id);
            $current = $work?->networkTest
                ? app(NetworkTestAssessmentResults::class)->completedImportReceipt($work->networkTest, $work, (int) $row->student_id)
                : collect($work?->status['assessment_json_imports'] ?? [])->last(fn ($receipt) => (int) $receipt['student_id'] === (int) $row->student_id);
            if (! $work?->teachingCourse || ($current['record_checksum'] ?? null) !== $row->revision
                || ! in_array((int) $row->student_id, $this->studentIds($work, null), true)) {
                $query->where('postmark_checked_at', $claim)->update(['postmark_next_check_at' => $claim->copy()->addHours(6)]);

                return;
            }
            $binding = $row->postmark_recipient_binding;
            if (! $binding) {
                $person = collect($this->export->participants($work->teachingCourse))->first(fn ($person) => $person['active']
                    && (int) $person['schooltool_person_id'] === (int) $row->student_id);
                $address = $person['email'] ?? null;
                if (! filter_var($address, FILTER_VALIDATE_EMAIL)) {
                    return;
                }
                $binding = self::binding($address, (string) (config('mail.mailers.postmark.message_stream_id') ?: 'outbound'));
            }
            $response = TeachingPostmark::request()->get('/messages/outbound/'.$row->provider_id.'/details');
            $result = $response->successful() ? $this->interpret($row, $binding, $response->json()) : [];
        } catch (Throwable) {
            // A provider outage cannot turn acceptance into proof or trigger a resend.
            return;
        }
        if ($result !== []) {
            $status = $result['postmark_status'];
            $recent = $this->date($row->accepted_at)?->gte($claim->copy()->subHour());
            $next = in_array($status, ['sent', 'delivered', 'bounced'], true)
                ? ($recent ? $claim->copy()->addMinutes(5) : $claim->copy()->addHours(2))
                : ($recent ? $claim->copy()->addMinute() : $claim->copy()->addMinutes(15));
            $query->where('postmark_checked_at', $claim)->where('provider_id', $row->provider_id)->update([
                ...$result, 'postmark_recipient_binding' => $binding, 'postmark_next_check_at' => $next,
            ]);
        }
    }

    private function interpret(object $row, string $binding, mixed $data): array
    {
        if (! is_array($data) || ($data['Sandboxed'] ?? null) !== false || ! is_string($data['MessageID'] ?? null)
            || strcasecmp($data['MessageID'], $row->provider_id) !== 0 || ($data['Tag'] ?? null) !== self::tag($row->id)
            || ! is_array($data['To'] ?? null) || count($data['To']) !== 1 || ! empty($data['Cc']) || ! empty($data['Bcc'])
            || ! is_array($data['MessageEvents'] ?? null)) {
            return [];
        }
        $address = $data['To'][0]['Email'] ?? null;
        $stream = $data['MessageStream'] ?? null;
        if (! is_string($address) || ! is_string($stream) || ! hash_equals($binding, self::binding($address, $stream))) {
            return [];
        }

        $eventTypes = ['Bounced' => 'bounced', 'Transient' => 'deferred', 'Delivered' => 'delivered'];
        $events = collect($data['MessageEvents'])->filter(fn ($event) => is_array($event) && is_string($event['Recipient'] ?? null)
            && strcasecmp($event['Recipient'], $address) === 0 && is_string($event['Type'] ?? null) && isset($eventTypes[$event['Type']]))
            ->map(fn ($event) => ['status' => $eventTypes[$event['Type']], 'time' => $this->date($event['ReceivedAt'] ?? null)]);
        if ($events->contains(fn ($event) => ! $event['time'])) {
            return [];
        }
        $event = $events->sortByDesc(fn ($event) => [$event['status'] === 'bounced', $event['time']->format('U.u'), $event['status'] === 'deferred'])
            ->first();
        $status = $event['status'] ?? match ($data['Status'] ?? null) {
            'Sent', 'Processed' => 'sent',
            'Queued' => 'queued',
            default => null,
        };
        $time = $event['time'] ?? $this->date($data['ReceivedAt'] ?? null);
        if (! $status || ! $time) {
            return [];
        }
        $prior = $row->postmark_status;
        $priorTime = $this->date($row->postmark_event_at);
        if ($prior === 'bounced' || ($status !== 'bounced' && (
            (in_array($prior, ['delivered', 'deferred'], true) && (! $event || ($priorTime && $time->lt($priorTime))))
            || ($prior === 'sent' && $status === 'queued')
        ))) {
            return ['postmark_status' => $prior, 'postmark_event_at' => $priorTime];
        }

        return ['postmark_status' => $status, 'postmark_event_at' => $time];
    }

    private function dispatch(Builder $query): void
    {
        foreach ($query->where(fn (Builder $q) => $q->whereNull('postmark_checked_at')->orWhere('postmark_checked_at', '<=', now()->subSeconds(30)))
            ->pluck('id') as $id) {
            RefreshTeachingWorkResultPostmark::dispatch($id);
        }
    }

    private function accepted(): Builder
    {
        return DB::table(TeachingWorkResultMail::DELIVERIES)->where('transport', 'postmark')->where('state', 'accepted')
            ->whereNotNull('provider_id')->whereNotNull('accepted_at');
    }

    private function available(): bool
    {
        return app()->isProduction() && filled(config('services.postmark.token'));
    }

    private function studentIds(TeachingCourseWork $work, ?string $date): array
    {
        return collect($this->entries->groupsForWork($work))->filter(fn ($group) => ! $date
            || ($group['date'] ?? $work->date_for_all_groups?->format('Y-m-d')) === $date)
            ->pluck('student_ids')->flatten()->map(fn ($id) => (int) $id)->unique()->all();
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/\A(\d{4})-(\d{2})-(\d{2})[ T](?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)?\z/', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return CarbonImmutable::parse($value, config('app.timezone'))->setTimezone(config('app.timezone'));
    }
}
