<?php

namespace App\Services;

use App\Jobs\SendTeachingWorkResultMail;
use App\Models\TeachingCourseWork;
use App\Models\User;
use App\Support\SchooltoolAssessmentJson;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Throwable;

class TeachingWorkResultMail
{
    public const DRAFTS = 'teaching_work_result_mail_drafts';

    public const DELIVERIES = 'teaching_work_result_mail_deliveries';

    private const SCHOOL_SIGNATURE_ACCOUNTS = [TeachingWorkAssignmentMessage::SCHOOL_REPLY_TO, 'guenther.kron@bildung.gv.at'];

    public function __construct(private TeachingWorkResultNotification $notifications, private TeachingSimulationMailpit $mailpit) {}

    public function view(TeachingCourseWork $work, User $actor, ?string $date, ?array $review = null): array
    {
        $transport = $this->transport($work, $actor);
        $source = $this->source($work, $actor, $date, $transport);
        $draft = $this->drafts($work, $actor, $date, $transport)->first();
        $current = $draft ? $this->open($draft) : null;
        $deliveries = $draft ? $this->deliveries($draft->id)->orderBy('student_id')->get() : collect();
        $previewHash = null;
        if ($review !== null && ! $this->hasPendingDelivery($deliveries) && ($review !== [] || $source['student_ids'] !== [])) {
            if ($review === [] && $current) {
                $selected = array_values(array_intersect($current['student_ids'], $source['student_ids']));
                $review = ['student_ids' => $selected ?: $source['student_ids'], 'subject' => $current['subject'], 'body' => $current['body']];
            }
            $current = $this->compose($work, $actor, $source, $review);
            if ($current['messages'] !== []) {
                $previewHash = $this->previewHash($work, $actor, $date, $transport, $draft?->id, $current);
            }
        }
        $current ??= $this->compose($work, $actor, $source, []);
        $selected = $work->networkTest ? array_values(array_intersect($current['student_ids'], $source['student_ids'])) : $current['student_ids'];
        $messages = $work->networkTest ? array_values(array_filter($current['messages'],
            fn (array $message): bool => in_array($message['student_id'], $selected, true))) : $current['messages'];
        $states = $deliveries->map($this->deliveryState(...));

        return [
            'work_id' => $work->id, 'course_id' => $work->teaching_course_id, 'transport' => $transport,
            'rows' => $source['rows'], 'workflow_blocked' => $source['workflow_blocked'],
            'draft_id' => $draft?->id, 'prepared_at' => $draft ? $this->date($draft->prepared_at)->toIso8601String() : null,
            'student_ids' => $selected, 'subject' => $current['subject'], 'body' => $current['body'],
            'sender' => $current['sender'], 'sender_name' => $current['sender_name'], 'reply_to' => $current['reply_to'],
            'messages' => $messages, 'deliveries' => $states, 'preview_hash' => $previewHash,
            'postmark_deliveries' => $source['postmark_deliveries'],
            'ready' => $review === null && $draft && $deliveries->isEmpty() && $this->matches($work, $actor, $source, $current),
            'can_resume' => $deliveries->contains(fn (object $row): bool => $row->state === 'queued' && $this->date($row->updated_at)->lt(now()->subMinutes(2))),
        ];
    }

    public function prepare(TeachingCourseWork $work, User $actor, array $input): void
    {
        DB::transaction(function () use ($work, $actor, $input): void {
            $locked = TeachingCourseWork::query()->lockForUpdate()->findOrFail($work->id);
            $date = $input['date'] ?? null;
            $transport = $this->transport($locked, $actor);
            $source = $this->source($locked, $actor, $date, $transport);
            $query = $this->drafts($locked, $actor, $date, $transport);
            $previous = $query->first();
            abort_unless($previous?->id === ($input['previous_id'] ?? null), 409, 'Die Vorbereitung wurde bereits geändert. Bitte den Dialog erneut öffnen.');
            abort_if($previous && $this->deliveries($previous->id)->whereIn('state', ['queued', 'sending', 'uncertain'])->exists(),
                409, 'Bitte zuerst den laufenden Versand abschließen oder seinen Status prüfen.');
            $draft = $this->compose($locked, $actor, $source, $input);
            abort_if($draft['messages'] === [], 422, 'Bitte mindestens eine zulässige Person auswählen.');
            $this->saveDraft($query, $locked, $actor, $date, $transport, $previous, $draft);
        });
    }

    public function confirm(TeachingCourseWork $work, User $actor, array $input): void
    {
        $ids = DB::transaction(function () use ($work, $actor, $input): array {
            $locked = TeachingCourseWork::query()->lockForUpdate()->findOrFail($work->id);
            $date = $input['date'] ?? null;
            $transport = $this->transport($locked, $actor);
            $this->assertVisible($locked);
            $query = $this->drafts($locked, $actor, $date, $transport);
            $previous = $query->first();
            $saved = $previous ? $this->open($previous) : [];
            if (($saved['confirmed_preview_hash'] ?? null) === $input['preview_hash']) {
                return [];
            }
            $conflict = 'Die angezeigte Vorschau hat sich geändert. Bitte prüfen Sie die aktuelle Fassung.';
            abort_unless($previous?->id === ($input['previous_id'] ?? null), 409, $conflict);
            abort_if($previous && $this->hasPendingDelivery($this->deliveries($previous->id)->get()), 409,
                'Bitte zuerst den laufenden Versand abschließen oder seinen Status prüfen.');

            $source = $this->source($locked, $actor, $date, $transport);
            $draft = $this->compose($locked, $actor, $source, $input);
            $hash = $this->previewHash($locked, $actor, $date, $transport, $previous?->id, $draft);
            abort_unless($draft['messages'] !== [] && hash_equals($hash, $input['preview_hash']), 409, $conflict);
            $this->assertTransportReady($transport);
            $id = $this->saveDraft($query, $locked, $actor, $date, $transport, $previous, [...$draft, 'confirmed_preview_hash' => $hash]);

            return $this->reserve($locked, $transport, $id, $draft);
        });
        $this->dispatch($ids);
    }

    public function queue(TeachingCourseWork $work, User $actor, ?string $date, string $id): void
    {
        $ids = DB::transaction(function () use ($work, $actor, $date, $id): array {
            $locked = TeachingCourseWork::query()->lockForUpdate()->findOrFail($work->id);
            $transport = $this->transport($locked, $actor);
            $this->assertVisible($locked);
            $draft = $this->drafts($locked, $actor, $date, $transport)->where('id', $id)->first();
            abort_unless($draft, 409, 'Bitte zuerst die aktuelle Nachricht vorbereiten.');
            $pending = $this->deliveries($id)->get();
            if ($pending->isNotEmpty()) {
                return $pending->filter(fn (object $row): bool => $row->state === 'queued' && $this->date($row->updated_at)->lt(now()->subMinutes(2)))
                    ->pluck('id')->all();
            }
            $this->assertTransportReady($transport);
            $prepared = $this->open($draft);
            $source = $this->source($locked, $actor, $date, $transport);
            abort_unless($this->matches($locked, $actor, $source, $prepared), 409, 'Bewertungen, Empfänger oder Nachricht haben sich geändert. Bitte erneut vorbereiten.');

            return $this->reserve($locked, $transport, $id, $prepared);
        });
        $this->dispatch($ids);
    }

    private function assertTransportReady(string $transport): void
    {
        if ($transport === 'mailpit') {
            $this->mailpit->assertSafe();

            return;
        }
        abort_unless(filled(config('services.postmark.token')), 422, 'Der Postmark-Versandzugang ist nicht konfiguriert.');
    }

    private function hasPendingDelivery(Collection $deliveries): bool
    {
        return $deliveries->contains(fn (object $row): bool => in_array($row->state, ['queued', 'sending', 'uncertain'], true));
    }

    private function previewHash(TeachingCourseWork $work, User $actor, ?string $date, string $transport, ?string $previous, array $draft): string
    {
        return hash_hmac('sha256', SchooltoolAssessmentJson::canonical([$work->id, $actor->id, $date, $transport, $previous, $draft]), (string) config('app.key'));
    }

    private function saveDraft(Builder $query, TeachingCourseWork $work, User $actor, ?string $date, string $transport, ?object $previous, array $draft): string
    {
        $id = (string) Str::uuid();
        $values = ['id' => $id, 'content' => Crypt::encryptString(json_encode($draft, JSON_THROW_ON_ERROR)), 'prepared_at' => now()];
        if ($previous) {
            $query->update($values);
        } else {
            $query->insert(['work_id' => $work->id, 'actor_id' => $actor->id, 'slot' => $date ?? 'all', 'transport' => $transport, ...$values]);
        }

        return $id;
    }

    private function reserve(TeachingCourseWork $work, string $transport, string $id, array $draft): array
    {
        $rows = [];
        foreach ($draft['bindings'] as $studentId => $binding) {
            $rows[] = ['id' => (string) Str::uuid(), 'draft_id' => $id, 'work_id' => $work->id, 'student_id' => $studentId,
                'revision' => $binding['record_checksum'], 'transport' => $transport, 'state' => 'queued', 'updated_at' => now()];
        }
        DB::table(self::DELIVERIES)->upsert($rows, ['work_id', 'student_id', 'revision', 'transport'], ['id', 'draft_id', 'state', 'updated_at']);

        return array_column($rows, 'id');
    }

    private function dispatch(array $ids): void
    {
        foreach ($ids as $deliveryId) {
            Bus::dispatch(new SendTeachingWorkResultMail($deliveryId));
        }
    }

    public function sendOne(string $id): void
    {
        $claimed = DB::table(self::DELIVERIES)->where('id', $id)->where('state', 'queued')
            ->update(['state' => 'sending', 'updated_at' => now()]);
        if (! $claimed) {
            return;
        }
        $delivery = DB::table(self::DELIVERIES)->where('id', $id)->first();
        if (! $delivery) {
            return;
        }
        DB::transaction(function () use ($delivery): void {
            // The release controller takes the same work lock. A confirmed withdrawal takes effect before the next message.
            $work = TeachingCourseWork::query()->lockForUpdate()->find($delivery->work_id);
            if (! $work || ! $this->deliveries($delivery->draft_id)->where('id', $delivery->id)->where('state', 'sending')->exists()) {
                return;
            }
            $prepared = DB::table(self::DRAFTS)->where('id', $delivery->draft_id)->where('work_id', $work->id)->first();
            try {
                abort_unless($prepared, 409);
                $actor = User::query()->findOrFail($prepared->actor_id);
                $transport = $this->transport($work, $actor);
                abort_unless($transport === $delivery->transport && $transport === $prepared->transport, 409);
                $draft = $this->open($prepared);
                abort_unless(($draft['actor_version'] ?? null) === hash('sha256', (string) $actor->auth_session_version)
                    && $draft['course_id'] === $work->teaching_course_id
                    && $draft['bindings'][$delivery->student_id]['record_checksum'] === $delivery->revision, 409);
                $message = collect($draft['messages'])->firstWhere('student_id', $delivery->student_id);
                $source = $this->source($work, $actor, $prepared->slot === 'all' ? null : $prepared->slot, $transport, $delivery->id);
                $current = $this->compose($work, $actor, $source, [...$draft, 'student_ids' => [$delivery->student_id]]);
                abort_unless($message && $current['messages'] === [$message] && $current['visibility'] === $draft['visibility']
                    && $current['bindings'][$delivery->student_id] === $draft['bindings'][$delivery->student_id]
                    && $current['sender'] === $draft['sender'] && $current['sender_name'] === $draft['sender_name']
                    && $current['reply_to'] === $draft['reply_to'] && $current['stream'] === $draft['stream'], 409);
            } catch (Throwable) {
                $this->mark($delivery->id, ['sending'], ['state' => 'blocked']);

                return;
            }
            try {
                $result = $this->submit($delivery, $draft, $message);
            } catch (Throwable) {
                $result = ['state' => 'uncertain'];
            }
            $this->mark($delivery->id, ['sending'], $result);
        });
    }

    public function reconcile(TeachingCourseWork $work, User $actor, ?string $date, string $id): void
    {
        $transport = $this->transport($work, $actor);
        $draft = $this->drafts($work, $actor, $date, $transport)->where('id', $id)->first();
        abort_unless($draft, 409, 'Diese Vorbereitung ist nicht mehr aktuell.');
        $this->deliveries($id)->where('state', 'sending')->where('updated_at', '<', now()->subMinutes(2))
            ->update(['state' => 'uncertain', 'updated_at' => now()]);
        $draft = $this->open($draft);
        foreach ($this->deliveries($id)->where('state', 'uncertain')->get() as $delivery) {
            $message = collect($draft['messages'])->firstWhere('student_id', $delivery->student_id);
            $receipt = $message ? $this->findReceipt($delivery, $draft, $message) : null;
            if ($receipt) {
                $this->mark($delivery->id, ['uncertain'], $receipt);
            }
        }
    }

    public static function evidence(array $workIds): array
    {
        if ($workIds === []) {
            return [];
        }

        $local = app()->isLocal();

        return DB::table(self::DELIVERIES)->whereIn('work_id', $workIds)->where('transport', $local ? 'mailpit' : 'postmark')
            ->where(function (Builder $query) use ($local): void {
                $query->where(fn (Builder $accepted) => $accepted->where('state', 'accepted')->whereNotNull('provider_id')->whereNotNull('accepted_at'));
                if (! $local) {
                    $query->orWhereIn('state', ['queued', 'sending', 'uncertain', 'blocked', 'rejected']);
                }
            })->orderBy('student_id')->orderBy('revision')->get()->groupBy('work_id')
            ->map(fn ($rows) => $rows->map(function (object $row) use ($local): array {
                $time = $local ? $row->accepted_at : (in_array($row->postmark_status, ['sent', 'delivered'], true) ? $row->postmark_event_at : null);
                $updated = CarbonImmutable::parse($row->updated_at);
                $state = $row->state === 'sending' && $updated->lt(now()->subMinutes(2)) ? 'uncertain' : $row->state;

                return ['student_id' => $row->student_id, 'record_checksum' => $row->revision,
                    'state' => $state, 'postmark_status' => $row->postmark_status,
                    'accepted_at' => $row->accepted_at ? CarbonImmutable::parse($row->accepted_at)->toIso8601String() : null,
                    'updated_at' => $updated->toIso8601String(),
                    'sent_at' => $time ? CarbonImmutable::parse($time)->toIso8601String() : null,
                    'origin' => $local ? 'schooltool_mailpit' : 'schooltool_postmark'];
            })->all())->all();
    }

    public function deliveryEvidence(TeachingCourseWork $work, User $actor): array
    {
        $this->transport($work, $actor);
        $this->assertVisible($work);

        return self::evidence([$work->id])[$work->id] ?? [];
    }

    public static function forgetWork(int $workId): void
    {
        DB::table(self::DELIVERIES)->where('work_id', $workId)->delete();
        DB::table(self::DRAFTS)->where('work_id', $workId)->delete();
    }

    private function transport(TeachingCourseWork $work, User $actor): string
    {
        abort_unless(! $actor->isExplicitlyInactive() && $work->teachingCourse && (int) $work->teachingCourse->user_id === (int) $actor->id
            && (int) $work->teachingCourse->school_id === (int) $actor->school_id
            && (int) $work->teachingCourse->schoolyear_id === (int) $actor->schoolyear_id
            && $actor->hasAnyRole(['admin', 'teaching_admin', 'teacher', 'super_admin']), 403, 'Nur die zuständige Lehrkraft kann Ergebnisbenachrichtigungen versenden.');
        if (app()->isLocal()) {
            return 'mailpit';
        }
        abort_unless(app()->isProduction(), 403, 'Der Ergebnisversand ist in dieser Umgebung nicht verfügbar.');
        abort_if(isset($work->status['local_test_copy']['source_work_id']), 422, 'Ergebnisbenachrichtigungen für Testkopien bleiben in Mailpit.');

        return 'postmark';
    }

    private function assertVisible(TeachingCourseWork $work): void
    {
        abort_unless($work->gradesVisibleToStudents() && ($work->automationEnabled() || $work->networkTest), 409,
            'Bitte zuerst die Bewertungen für den Schülerbereich freigeben.');
    }

    private function source(TeachingCourseWork $work, User $actor, ?string $date, string $transport, ?string $ownDelivery = null): array
    {
        $this->assertVisible($work);
        $preview = $this->notifications->preview($work, $actor, ['date' => $date], direct: true);
        $existing = DB::table(self::DELIVERIES)->where('work_id', $work->id)->where('transport', $transport)
            ->whereIn('state', ['queued', 'sending', 'uncertain', 'accepted', 'blocked', 'rejected'])->get()->groupBy('student_id');
        $preview['postmark_deliveries'] = [];
        $isNetworkTest = $work->networkTest !== null;
        foreach ($preview['rows'] as &$row) {
            $revision = $preview['bindings'][$row['student_id']]['record_checksum'] ?? null;
            $recipientDeliveries = $existing[$row['student_id']] ?? collect();
            $delivery = $recipientDeliveries->first(fn (object $delivery): bool => $delivery->revision === $revision && $delivery->id !== $ownDelivery);
            if ($isNetworkTest) {
                $previous = $recipientDeliveries->filter(fn (object $item): bool => $item->revision !== $revision && $item->id !== $ownDelivery)
                    ->sortByDesc('updated_at')->first();
                $row['delivery'] = $delivery ? $this->deliveryState($delivery) : null;
                $row['previous_delivery'] = $previous ? $this->deliveryState($previous) : null;
            }
            if ($delivery && $transport === 'postmark') {
                $preview['postmark_deliveries'][] = $this->deliveryState($delivery);
            }
            if ($delivery && $row['eligible'] && ! in_array($delivery->state, ['blocked', 'rejected'], true)) {
                $row['eligible'] = false;
                $row['status'] = match ($delivery->state) {
                    'accepted' => $transport === 'mailpit' ? 'In Mailpit bestätigt' : match ($delivery->postmark_status) {
                        'sent' => 'Von Postmark versandt',
                        'delivered' => 'Vom Empfängerserver angenommen',
                        'deferred' => 'Zustellung verzögert',
                        'bounced' => 'Unzustellbar',
                        default => 'Von Postmark angenommen',
                    },
                    'uncertain' => 'Versandstatus ungeklärt',
                    default => 'Versand läuft',
                };
            }
        }
        unset($row);
        $preview['student_ids'] = array_column(array_values(array_filter($preview['rows'], fn ($row): bool => $row['eligible'])), 'student_id');

        return $preview;
    }

    private function deliveryState(object $delivery): array
    {
        return [
            'student_id' => $delivery->student_id,
            'state' => $this->stalled($delivery) ? 'uncertain' : $delivery->state,
            'accepted_at' => $delivery->accepted_at ? $this->date($delivery->accepted_at)->toIso8601String() : null,
            'postmark_status' => $delivery->postmark_status,
            'postmark_event_at' => $delivery->postmark_event_at ? $this->date($delivery->postmark_event_at)->toIso8601String() : null,
            'updated_at' => $this->date($delivery->updated_at)->toIso8601String(),
        ];
    }

    private function compose(TeachingCourseWork $work, User $actor, array $source, array $input): array
    {
        $ids = array_map('intval', $input['student_ids'] ?? $source['student_ids']);
        sort($ids);
        abort_unless(array_diff($ids, $source['student_ids']) === [], 409, 'Die Auswahl enthält offene, nicht mehr zugeordnete oder bereits informierte Personen.');
        $identity = TeachingWorkAssignmentMessage::deliveryIdentity($actor, (string) $work->teachingCourse->school->long_name);
        if (in_array(strtolower(trim((string) $actor->email)), self::SCHOOL_SIGNATURE_ACCOUNTS, true)) {
            $identity['signature'] = TeachingWorkAssignmentMessage::SCHOOL_SIGNATURE;
        }
        $title = trim(preg_replace('/\s+/u', ' ', $work->title));
        $subject = trim($input['subject'] ?? 'Ergebnisse zur Leistungsfeststellung: '.$title);
        abort_if($subject === '' || preg_match('/[\r\n]/', $subject), 422, 'Bitte einen gültigen Betreff eingeben.');
        $body = array_key_exists('body', $input) ? trim((string) $input['body']) : 'Ihre Ergebnisse können Sie auf Schooltool einsehen.';
        $notice = 'die Korrektur Ihrer Ausarbeitung zur Leistungsfeststellung „'.$title.'“ ist abgeschlossen.';
        $url = TeachingWorkResultNotification::LINK;
        $note = TeachingWorkResultNotification::AI_NOTE;
        $messages = [];
        foreach ($source['rows'] as $row) {
            if (! in_array($row['student_id'], $ids, true)) {
                continue;
            }
            $paragraphs = array_values(array_filter([$notice, $body], fn (string $part): bool => $part !== ''));
            $messages[] = ['student_id' => $row['student_id'], 'name' => $row['first_name'].' '.$row['last_name'],
                'email' => $row['email'], 'subject' => $subject,
                'text' => implode("\n\n", [$row['greeting'], ...$paragraphs, 'Ergebnisse auf Schooltool ansehen: '.$url,
                    $note, implode("\n", $identity['signature']), 'Anhänge: keine']),
                'html' => view('emails.schooltool-postmark-test', ['subject' => $subject, 'salutation' => $row['greeting'],
                    'paragraphs' => $paragraphs, 'resultUrl' => $url, 'resultNote' => $note, 'signature' => $identity['signature']])->render()];
        }

        return [...$identity, 'actor_version' => hash('sha256', (string) $actor->auth_session_version),
            'course_id' => $work->teaching_course_id, 'subject' => $subject, 'body' => $body, 'student_ids' => $ids, 'messages' => $messages,
            'bindings' => array_intersect_key($source['bindings'], array_flip($ids)), 'visibility' => $work->status['grade_visibility']['changed_at'] ?? null];
    }

    private function matches(TeachingCourseWork $work, User $actor, array $source, array $draft): bool
    {
        if (array_diff($draft['student_ids'], $source['student_ids']) !== []) {
            return false;
        }

        return hash_equals(SchooltoolAssessmentJson::digest($draft), SchooltoolAssessmentJson::digest($this->compose($work, $actor, $source, $draft)));
    }

    private function submit(object $delivery, array $draft, array $message): array
    {
        $tag = $this->tag($delivery);
        if ($delivery->transport === 'mailpit') {
            $id = $this->mailpit->send(['From' => ['Email' => $draft['sender'], 'Name' => $draft['sender_name']],
                'ReplyTo' => [['Email' => $draft['reply_to']]], 'To' => [['Email' => $message['email']]],
                'Subject' => $message['subject'], 'Text' => $message['text'], 'HTML' => $message['html'],
                'Headers' => ['Message-ID' => '<'.$tag.'@schooltool.test>'], 'Tags' => ['Schooltool-Ergebnisse']]);

            return $this->mailpitReceipt($id, $draft, $message) ?? ['state' => 'uncertain'];
        }
        $response = TeachingPostmark::request()->post('/email', [
            'From' => (new Address($draft['sender'], $draft['sender_name']))->toString(), 'ReplyTo' => $draft['reply_to'],
            'To' => $message['email'], 'Subject' => $message['subject'], 'TextBody' => $message['text'], 'HtmlBody' => $message['html'],
            'MessageStream' => $draft['stream'], 'Tag' => $tag, 'TrackOpens' => false, 'TrackLinks' => 'None',
        ]);
        $data = $response->json();
        if ($response->successful() && ($data['ErrorCode'] ?? null) === 0 && Str::isUuid($data['MessageID'] ?? '')
            && strcasecmp((string) ($data['To'] ?? ''), $message['email']) === 0 && filled($data['SubmittedAt'] ?? null)) {
            return [...$this->accepted($data['MessageID'], $data['SubmittedAt']),
                'postmark_recipient_binding' => TeachingWorkResultPostmark::binding($message['email'], $draft['stream'])];
        }

        return ['state' => in_array($response->status(), [401, 422], true) && is_int($data['ErrorCode'] ?? null)
            && $data['ErrorCode'] > 0 ? 'rejected' : 'uncertain'];
    }

    private function findReceipt(object $delivery, array $draft, array $message): ?array
    {
        $tag = $this->tag($delivery);
        if ($delivery->transport === 'mailpit') {
            $this->mailpit->assertSafe();
            $id = $this->mailpit->findMessage($tag.'@schooltool.test');

            return $id ? $this->mailpitReceipt($id, $draft, $message) : null;
        }
        $rows = TeachingPostmark::request()->get('/messages/outbound', [
            'tag' => $tag, 'recipient' => $message['email'], 'messagestream' => $draft['stream'], 'count' => 2, 'offset' => 0,
        ])->throw()->json('Messages');
        $match = is_array($rows) && count($rows) === 1 ? $rows[0] : [];
        if (Str::isUuid($match['MessageID'] ?? '') && ($match['Tag'] ?? null) === $tag
            && count($match['To'] ?? []) === 1 && strcasecmp($match['To'][0]['Email'] ?? '', $message['email']) === 0
            && ($match['Subject'] ?? null) === $message['subject'] && filled($match['ReceivedAt'] ?? null)) {
            return [...$this->accepted($match['MessageID'], $match['ReceivedAt']),
                'postmark_recipient_binding' => TeachingWorkResultPostmark::binding($message['email'], $draft['stream'])];
        }

        return null;
    }

    private function mailpitReceipt(string $id, array $draft, array $message): ?array
    {
        $saved = $this->mailpit->message($id);
        if (($saved['Subject'] ?? null) === $message['subject'] && count($saved['To'] ?? []) === 1
            && strcasecmp($saved['To'][0]['Address'] ?? '', $message['email']) === 0
            && strcasecmp($saved['From']['Address'] ?? '', $draft['sender']) === 0
            && $this->mailpitBody($saved['HTML'] ?? '') === $this->mailpitBody($message['html'])
            && $this->mailpitBody($saved['Text'] ?? '') === $this->mailpitBody($message['text'])) {
            return $this->accepted($id, $saved['Date'] ?? now()->toIso8601String());
        }

        return null;
    }

    private function mailpitBody(string $body): string
    {
        return rtrim(str_replace("\r\n", "\n", $body));
    }

    private function tag(object $delivery): string
    {
        return TeachingWorkResultPostmark::tag($delivery->id);
    }

    private function accepted(string $id, string $time): array
    {
        return ['state' => 'accepted', 'provider_id' => $id, 'accepted_at' => CarbonImmutable::parse($time)->setTimezone(config('app.timezone'))];
    }

    private function stalled(object $delivery): bool
    {
        return $delivery->state === 'sending' && $this->date($delivery->updated_at)->lt(now()->subMinutes(2));
    }

    private function date(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, config('app.timezone'));
    }

    private function mark(string $id, array $from, array $values): void
    {
        DB::table(self::DELIVERIES)->where('id', $id)->whereIn('state', $from)->update([...$values, 'updated_at' => now()]);
    }

    private function drafts(TeachingCourseWork $work, User $actor, ?string $date, string $transport): Builder
    {
        return DB::table(self::DRAFTS)->where('work_id', $work->id)->where('actor_id', $actor->id)
            ->where('slot', $date ?? 'all')->where('transport', $transport);
    }

    private function deliveries(string $draftId): Builder
    {
        return DB::table(self::DELIVERIES)->where('draft_id', $draftId);
    }

    private function open(object $draft): array
    {
        return json_decode(Crypt::decryptString($draft->content), true, flags: JSON_THROW_ON_ERROR);
    }
}
