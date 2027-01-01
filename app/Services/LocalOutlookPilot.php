<?php

namespace App\Services;

use App\Models\AbsenceCorrespondence;
use App\Models\User;
use App\Models\WebUntisAbsence;
use App\Support\LocalAbsenceStartDate;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

class LocalOutlookPilot
{
    public const FIRST_PARENT_MAIL_DATE = '2026-12-20';

    public function __construct(private Filesystem $files, private LocalAbsenceStartDate $startDate, private AbsenceEvidencePeriod $period) {}

    /** @return list<?string> */
    public function accounts(User $owner): array
    {
        $file = $this->directory($owner).'/accounts.json';

        return $this->files->isFile($file) ? $this->files->json($file) : [];
    }

    public function archivedMail(User $owner, array $accounts): array
    {
        $slots = [];
        foreach (array_slice($accounts, 0, 3) as $position => $email) {
            if (is_string($email) && $email !== '') {
                $slots[hash('sha256', $email)] = $position + 1;
            }
        }
        if ($slots === []) {
            return [];
        }

        return AbsenceCorrespondence::query()
            ->where('school_id', $owner->school_id)
            ->where('schoolyear_id', $owner->schoolyear_id)
            ->where('user_id', $owner->id)
            ->where('source', AbsenceCorrespondence::OUTLOOK)
            ->whereIn('mailbox_key', array_keys($slots))
            ->orderByDesc('message_at')->orderByDesc('id')
            ->get(['id', 'mailbox_key', 'sender', 'subject', 'message_at'])
            ->groupBy('mailbox_key')
            ->map(fn ($messages, string $mailboxKey): array => [
                'slot' => $slots[$mailboxKey],
                'messages' => $messages->map(fn (AbsenceCorrespondence $message): array => [
                    'id' => $message->id,
                    'sender' => $message->sender,
                    'subject' => $message->subject,
                    'received' => $message->message_at->toISOString(),
                ])->all(),
            ])->values()->all();
    }

    /** @param list<?string> $accounts
     * @return list<?string>
     */
    public function save(User $owner, array $accounts): array
    {
        $directory = $this->directory($owner);
        $this->files->ensureDirectoryExists($directory, 0700, true);
        $this->files->replace($directory.'/accounts.json', json_encode($accounts, JSON_THROW_ON_ERROR));

        return $accounts;
    }

    /** @return array{status: string, subjects?: list<string>} */
    public function run(User $owner, int $slot, string $action): array
    {
        $email = $this->accounts($owner)[$slot - 1] ?? null;
        abort_unless(is_string($email), 404);

        return $this->mailboxResult($this->browserRequest($action, $this->browserAccount($owner, $email)));
    }

    /** @return list<array{slot: int, status: string, subjects?: list<string>}> */
    public function subjectsForAll(User $owner): array
    {
        $accounts = [];
        foreach (array_slice($this->accounts($owner), 0, 3) as $position => $email) {
            if (is_string($email)) {
                $accounts[] = ['slot' => $position + 1, ...$this->browserAccount($owner, $email)];
            }
        }

        if ($accounts === []) {
            return [];
        }

        $response = $this->browserRequest('subjects-all', ['accounts' => $accounts]);
        $results = array_column($response['results'] ?? [], null, 'slot');

        return array_map(fn (array $account): array => [
            'slot' => $account['slot'],
            ...$this->mailboxResult($results[$account['slot']] ?? ['status' => $response['status'] ?? 'unavailable']),
        ], $accounts);
    }

    public function checkAccounts(User $owner): array
    {
        $accounts = [];
        foreach ($this->accounts($owner) as $position => $email) {
            if (is_string($email)) {
                $accounts[] = ['slot' => $position + 1, ...$this->browserAccount($owner, $email)];
            }
        }
        if ($accounts === []) {
            return [];
        }
        $response = $this->browserRequest('check-all', ['accounts' => $accounts], timeout: 100);
        $results = array_column($response['results'] ?? [], 'status', 'slot');

        return array_map(fn (array $account): array => [
            'slot' => $account['slot'],
            'status' => $results[$account['slot']] ?? $response['status'] ?? 'unavailable',
        ], $accounts);
    }

    public function parentMailForAll(User $owner, WebUntisClassAdministration $administration, string|array|null $classes = null, ?Closure $progress = null): array
    {
        $directory = $this->directory($owner);
        $lock = Cache::store('file')->lock('outlook-parent-mail:'.hash('sha256', $directory), 150);
        abort_unless($lock->get(), 409, 'Für diese Postfächer läuft bereits ein Abruf.');

        try {
            $classes = (array) $classes;
            sort($classes, SORT_STRING);
            $classKey = $classes === [] ? '' : '-'.hash('sha256', implode("\n", $classes));
            $className = count($classes) === 1 ? $classes[0] : null;
            $checkpoint = $directory.'/open-absence-mail-content-'.(int) $owner->schoolyear_id.$classKey.'.json';
            $lastReads = $this->files->isFile($checkpoint) ? $this->files->json($checkpoint) : [];
            $initialStart = $this->startDate->get()?->utc()->format('Y-m-d\TH:i:s.v\Z');
            $reviewDate = $this->startDate->reviewDate($owner);
            $reviewStart = $reviewDate === null ? null : CarbonImmutable::parse($reviewDate)->utc()->format('Y-m-d\TH:i:s.v\Z');
            $firstRead = CarbonImmutable::parse(self::FIRST_PARENT_MAIL_DATE, 'Europe/Vienna')->utc()->format('Y-m-d\TH:i:s.v\Z');
            $until = now('UTC')->format('Y-m-d\TH:i:s.v\Z');
            $accounts = [];
            foreach ($this->accounts($owner) as $position => $email) {
                if (is_string($email)) {
                    $accounts[] = ['slot' => $position + 1, 'since' => $reviewStart ?? $lastReads[$email] ?? $initialStart ?? $firstRead, ...$this->browserAccount($owner, $email)];
                }
            }
            if ($accounts === []) {
                return [];
            }

            $progress?->__invoke('outlook_contacts');
            $administration->schoolyear($owner);
            $roster = $administration->roster($owner);
            if ($classes !== []) {
                abort_unless(array_diff($classes, $administration->headClasses($owner)) === [], 403);
                $roster->whereIn('import116.class', $classes);
            }
            $allParents = $this->parentAddresses((clone $roster)->get(['mother_email', 'father_email']));
            $students = $roster->whereExists(function (Builder $query) use ($owner): void {
                $query->selectRaw('1')->from((new WebUntisAbsence)->getTable().' as open_absence')
                    ->where('open_absence.school_id', $owner->school_id)
                    ->where('open_absence.schoolyear_id', $owner->schoolyear_id)
                    ->whereColumn('open_absence.student_code', 'import116.student_code')
                    ->whereColumn('open_absence.class_name', 'import116.class')
                    ->where('open_absence.status', 'open')
                    ->where(fn (Builder $open) => $open->whereNull('open_absence.webuntis_open')->orWhere('open_absence.webuntis_open', true));
            })->get(['first_name', 'last_name', 'mother_email', 'father_email']);
            if ($students->isEmpty() && $allParents === []) {
                return array_map(fn (array $account): array => ['slot' => $account['slot'], 'status' => 'no_open_absences'], $accounts);
            }
            $parents = $this->parentAddresses($students);
            $announcementParents = array_values(array_diff($allParents, $parents));
            $names = $students->flatMap(fn ($student): array => [$student->first_name, $student->last_name])
                ->map(fn (?string $name): string => trim($name ?? ''))->filter()->unique(fn (string $name): string => mb_strtolower($name))
                ->values()->all();

            $progress?->__invoke('outlook_search');
            $response = $this->browserRequest('parent-mail-all', [
                ...compact('accounts', 'parents', 'names', 'until', 'announcementParents'), 'includeContent' => true,
            ], timeout: 100);
            $results = array_column($response['results'] ?? [], null, 'slot');
            $progress?->__invoke('outlook_review');
            $knownParents = array_fill_keys($parents, true);
            $futureParents = array_fill_keys($announcementParents, true);
            $output = [];
            $archive = [];
            $updated = false;
            foreach ($accounts as ['slot' => $slot, 'email' => $email, 'since' => $since]) {
                $result = $results[$slot] ?? ['status' => $response['status'] ?? 'unavailable'];
                $status = $result['status'] ?? 'unavailable';
                $mail = ['slot' => $slot, 'status' => $status, 'since' => $since, 'last_checked' => $lastReads[$email] ?? null];
                if (in_array($status, ['ready', 'partial'], true)) {
                    $messages = $this->parentMessages($result['messages'] ?? null, $knownParents, $futureParents, $names, $since, $until);
                    if ($messages === null) {
                        $mail['status'] = 'unsupported';
                    } else {
                        $readUnverified = max(0, (int) ($result['read_unverified'] ?? 0));
                        if ($status === 'ready' && $readUnverified === 0) {
                            $lastReads[$email] = $until;
                            $updated = true;
                            $mail['last_checked'] = $until;
                        } else {
                            $mail['status'] = 'partial';
                        }
                        $mail['read_unverified'] = $readUnverified;
                        $mail['messages'] = array_map(fn (array $message): array => [
                            'sender' => $message['sender'], 'subject' => $message['subject'], 'received' => $message['message_at'],
                        ], $messages);
                        $archive[$email] = $messages;
                    }
                }
                $output[] = $mail;
            }
            if ($archive !== []) {
                $progress?->__invoke('outlook_save');
            }
            DB::transaction(function () use ($owner, $archive, $className): void {
                foreach ($archive as $email => $messages) {
                    if ($className !== null) {
                        $messages = array_map(fn (array $message): array => [...$message, 'class_name' => $className], $messages);
                    }
                    AbsenceCorrespondence::storeMessages($owner, AbsenceCorrespondence::OUTLOOK, $email, hash('sha256', $email), $messages);
                }
            });
            if ($updated) {
                $this->files->replace($checkpoint, json_encode($lastReads, JSON_THROW_ON_ERROR));
            }

            return $output;
        } finally {
            $lock->release();
        }
    }

    private function parentAddresses(Collection $students): array
    {
        return $students->flatMap(fn ($student): array => [$student->mother_email, $student->father_email])
            ->map(fn (?string $email): string => mb_strtolower(trim($email ?? '')))
            ->filter(fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->uniqueStrict()->values()->all();
    }

    private function parentMessages(mixed $messages, array $parents, array $futureParents, array $names, string $since, string $until): ?array
    {
        if (! is_array($messages) || ! array_is_list($messages)) {
            return null;
        }
        $terms = implode('|', array_map(fn (string $name): string => preg_quote($name, '/'), $names));
        $output = [];
        foreach ($messages as $message) {
            if (! is_array($message) || ! is_string($message['sender'] ?? null)
                || ! is_string($message['subject'] ?? null) || ! is_string($message['received'] ?? null)
                || ! is_string($message['content'] ?? null) || ! is_string($message['id'] ?? null) || $message['id'] === ''
                || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\z/', $message['received'])) {
                return null;
            }
            $sender = mb_strtolower(trim($message['sender']));
            $sentAt = is_string($message['sent_at'] ?? null)
                && preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\z/', $message['sent_at'])
                ? CarbonImmutable::parse($message['sent_at'])->setTimezone('Europe/Vienna') : null;
            $match = isset($parents[$sender]) || ($terms !== ''
                && preg_match('/(?<![\p{L}\p{N}])(?:'.$terms.')(?![\p{L}\p{N}])/iu', $message['subject']."\n".$message['content']) === 1);
            if (! $match && isset($futureParents[$sender])) {
                $reference = $sentAt ?? CarbonImmutable::parse($message['received'])->setTimezone('Europe/Vienna');
                $period = $this->period->interpret($message['subject'], $message['content'], $reference, $sentAt);
                $match = $period['evidence'] && (($period['days'] === [] && ! empty($message['attachments']))
                    || (! $period['date_unclear'] && array_any($period['days'], fn (string $day): bool => $day >= $reference->toDateString())));
            }
            if ($match && $message['received'] >= $since && $message['received'] < $until) {
                $output[] = [
                    'id' => $message['id'], 'sender' => $sender, 'subject' => $message['subject'],
                    'message_at' => $message['received'], 'content' => $message['content'],
                    ...($sentAt === null ? [] : ['sent_at' => $sentAt->toISOString()]),
                    ...(is_array($message['attachments'] ?? null) ? ['attachments' => $message['attachments']] : []),
                ];
            }
        }

        return $output;
    }

    /** @return array{profile: string, email: string} */
    private function browserAccount(User $owner, string $email): array
    {
        return ['profile' => $this->directory($owner).'/profiles/'.hash('sha256', $email), 'email' => $email];
    }

    private function browserRequest(string $action, array $input, int $timeout = 43): array
    {
        $environmentKeys = ['SYSTEMROOT', 'WINDIR', 'PATH', 'PATHEXT', 'COMSPEC', 'USERPROFILE', 'USERNAME', 'LOCALAPPDATA', 'APPDATA', 'TEMP', 'TMP', 'PROGRAMFILES', 'PROGRAMFILES(X86)', 'PROGRAMW6432', 'PROGRAMDATA'];
        $environment = array_fill_keys(array_keys(array_merge($_SERVER, $_ENV, getenv())), false);
        foreach ($environmentKeys as $key) {
            if (($value = getenv($key)) !== false) {
                $environment[$key] = $value;
            }
        }

        $previousLimit = (int) ini_get('max_execution_time');
        try {
            set_time_limit($timeout + 5);
            $process = Process::path(base_path())->env($environment)->timeout($timeout)
                ->input(json_encode($input, JSON_THROW_ON_ERROR))->run(['node', base_path('scripts/local-outlook-pilot.cjs'), $action]);
        } catch (ProcessTimedOutException) {
            return ['status' => 'timeout'];
        } catch (RuntimeException) {
            return ['status' => 'unavailable'];
        } finally {
            set_time_limit($previousLimit);
        }

        $result = json_decode($process->output(), true);

        return $process->successful() && is_array($result) ? $result : ['status' => 'unavailable'];
    }

    /** @return array{status: string, subjects?: list<string>} */
    private function mailboxResult(array $result): array
    {
        $status = $result['status'] ?? null;
        if (! in_array($status, ['opened', 'ready', 'login_required', 'account_unverified', 'busy', 'unsupported', 'unavailable', 'timeout'], true)) {
            return ['status' => 'unavailable'];
        }

        if ($status === 'ready') {
            $subjects = $result['subjects'] ?? null;
            if (! is_array($subjects) || ! array_is_list($subjects) || count($subjects) > 5 || count(array_filter($subjects, 'is_string')) !== count($subjects)) {
                return ['status' => 'unsupported'];
            }

            return ['status' => $status, 'subjects' => $subjects];
        }

        return ['status' => $status];
    }

    private function directory(User $owner): string
    {
        $localAppData = getenv('LOCALAPPDATA');
        abort_unless(PHP_OS_FAMILY === 'Windows' && is_string($localAppData) && is_dir($localAppData), 503);

        $identity = hash('sha256', implode("\n", [base_path(), $owner->school_id, $owner->getKey(), mb_strtolower((string) $owner->email)]));

        return $localAppData.'/Schooltool/OutlookPilot/'.$identity;
    }
}
