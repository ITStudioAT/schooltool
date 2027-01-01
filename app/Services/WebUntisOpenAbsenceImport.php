<?php

namespace App\Services;

use App\Models\Import116;
use App\Models\User;
use App\Models\WebUntisAbsence;
use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WebUntisOpenAbsenceImport
{
    private const HEADERS = [
        'Langname', 'Vorname', 'Klasse', 'Beginndatum', 'Beginnzeit', 'Enddatum', 'Endzeit', 'Status',
    ];

    public function __construct(
        private WebUntisClassAdministration $administration,
        private WebUntisStoffService $browser,
        private WebUntisInbox $inbox,
    ) {}

    public function run(User $user, string $className, #[\SensitiveParameter] ?array $login = null): array
    {
        abort_unless(in_array($className, $this->administration->headClasses($user), true), 403);
        $year = $this->administration->schoolyear($user);
        $from = substr((string) $year->from, 0, 10);
        $until = substr((string) $year->until, 0, 10);
        $today = now('Europe/Vienna')->toDateString();
        abort_unless($from !== '' && $until !== '' && $from <= $today && $today <= $until, 422,
            'Wähle für den Abruf das laufende Schuljahr.');

        $url = $this->administration->schoolUrl($user);
        abort_if($url === null, 422, 'Für diese Schule ist kein WebUntis-Zugang eingerichtet.');
        $scope = [...$this->administration->schoolScope($user), 'class_name' => $className];
        $lock = Cache::store('file')->lock('webuntis-open-absences:'.hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR)), 300);
        abort_unless($lock->get(), 409, 'Für diese Klasse läuft bereits ein Abruf.');

        try {
            $range = compact('className', 'from', 'until');
            $binding = hash('sha256', json_encode([$scope, $user->id, $user->email, $url], JSON_THROW_ON_ERROR));
            $attempt = $login === null ? null : $this->claimLogin($binding, $login);
            $report = $attempt === null
                ? $this->browser->readAbsences($user, $url, $range)
                : $this->browser->readAbsences($user, $url, $range, $attempt);
            if (($report['status'] ?? null) === 'login_required' && isset($report['publicKey'], $report['privateKey'])) {
                return $this->loginChallenge($binding, $report);
            }
            abort_unless($report['ok'], ($report['status'] ?? null) === 'busy' ? 409 : 502,
                $report['message'] ?? 'WebUntis hat keinen Bericht geliefert.');
            $rows = $this->parseReport($report['csv'], $className, $from, $until);

            return DB::transaction(function () use ($user, $className, $scope, $year, $rows, $report, $url): array {
                $currentYear = $this->administration->schoolyear($user, lock: true);
                $currentUser = $user->fresh();
                abort_unless($currentUser && $this->administration->schoolScope($currentUser) === $this->administration->schoolScope($user)
                    && $currentUser->email === $user->email && $this->administration->schoolUrl($currentUser) === $url
                    && $currentYear->from === $year->from && $currentYear->until === $year->until, 409,
                    'Die Schuljahreszuordnung hat sich während des Abrufs geändert.');
                abort_unless(in_array($className, $this->administration->headClasses($currentUser), true), 403);

                $saved = $this->syncRows($currentUser, $scope, $rows);
                $saved['inbox_checked'] = $this->inbox->record($currentUser, $url, $report['inbox'] ?? null);

                return $saved;
            });
        } finally {
            $lock->release();
        }
    }

    private function loginChallenge(string $binding, #[\SensitiveParameter] array $report): array
    {
        $id = (string) Str::uuid();
        $stored = Cache::store('file')->put(
            "webuntis-absence-login:$binding:$id",
            Crypt::encryptString($report['privateKey']),
            now()->addMinutes(3),
        );
        abort_unless($stored, 503, 'Die WebUntis-Anmeldung ist momentan nicht verfügbar.');

        return ['login' => ['id' => $id, 'key' => $report['publicKey']], 'message' => $report['message']];
    }

    private function claimLogin(string $binding, #[\SensitiveParameter] array $login): ?array
    {
        $id = $login['id'];
        $key = Cache::store('file')->pull("webuntis-absence-login:$binding:$id");
        if (! is_string($key)) {
            return null;
        }

        return [
            'privateKey' => Crypt::decryptString($key),
            'encryptedUsername' => $login['encryptedUsername'],
            'encryptedPassword' => $login['encryptedPassword'],
        ];
    }

    private function parseReport(string $csv, string $className, string $from, string $until): array
    {
        $encoding = str_starts_with($csv, "\xFF\xFE") ? 'UTF-16LE' : (str_starts_with($csv, "\xFE\xFF") ? 'UTF-16BE' : null);
        if ($encoding !== null || ! mb_check_encoding($csv, 'UTF-8')) {
            $csv = mb_convert_encoding($csv, 'UTF-8', $encoding ?? 'Windows-1252');
        }
        $stream = fopen('php://temp', 'w+b');
        try {
            fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $csv));
            rewind($stream);
            $columns = fgetcsv($stream, separator: "\t", escape: '') ?: [];
            $indexes = array_flip(array_map('strval', $columns));
            $this->validateReport(count($columns) === count($indexes) && array_diff(self::HEADERS, $columns) === []);
            $rows = [];
            while (($fields = fgetcsv($stream, separator: "\t", escape: '')) !== false) {
                if ($fields === [null]) {
                    continue;
                }
                $this->validateReport(count($fields) === count($columns));
                $column = fn (string $name): string => trim((string) $fields[$indexes[$name]]);
                $this->validateReport($this->normalize($column('Klasse')) === $this->normalize($className));
                if (! in_array($this->normalize($column('Status')), ['', 'offen', '[offen]'], true)) {
                    continue;
                }

                $date = $this->date($column('Beginndatum'));
                $end = $this->date($column('Enddatum'));
                $startTime = $this->time($column('Beginnzeit'));
                $endTime = $this->time($column('Endzeit'));
                $this->validateReport($date >= $from && $date <= $until && $date <= $end
                    && (($startTime === null) === ($endTime === null))
                    && ($date !== $end || $startTime === null || $startTime <= $endTime));
                $rows[] = [
                    'name' => $this->nameKey($column('Vorname'), $column('Langname')),
                    'absence_date' => $date,
                    'ends_on' => $end,
                    'starts_at' => $startTime,
                    'ends_at' => $endTime,
                ];
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    private function syncRows(User $user, array $scope, array $rows): array
    {
        $students = $this->administration->roster($user)->where('class', $scope['class_name'])
            ->get(['student_code', 'first_name', 'last_name'])
            ->groupBy(fn (Import116 $student): string => $this->nameKey((string) $student->first_name, (string) $student->last_name));
        $seen = [];
        $added = 0;
        $unmatched = 0;
        foreach ($rows as $row) {
            $matches = $students->get($row['name']);
            if ($matches?->count() !== 1 || blank($matches->first()->student_code)) {
                $unmatched++;

                continue;
            }
            $student = $matches->first();
            unset($row['name']);
            $key = hash('sha256', json_encode([$student->student_code, $row], JSON_THROW_ON_ERROR));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $record = WebUntisAbsence::query()->firstOrCreate([...$scope, 'webuntis_key' => $key], [
                ...$row,
                'student_code' => $student->student_code,
                'student_name' => trim($student->first_name.' '.$student->last_name),
                'status' => 'open',
                'webuntis_open' => true,
                'created_by' => $user->id,
                'updated_by' => $user->id,
                'request_id' => (string) Str::uuid(),
            ]);
            if ($record->wasRecentlyCreated) {
                $added++;
            } elseif (! $record->webuntis_open) {
                $record->update(['webuntis_open' => true]);
            }
        }
        if ($unmatched === 0) {
            WebUntisAbsence::query()->where($scope)->where('webuntis_open', true)
                ->whereNotIn('webuntis_key', array_keys($seen))->update(['webuntis_open' => false]);
        }

        return ['found' => count($seen), 'added' => $added, 'unmatched' => $unmatched];
    }

    private function date(string $value): string
    {
        $date = DateTimeImmutable::createFromFormat('!j.n.Y', $value);
        $this->validateReport($date !== false && DateTimeImmutable::getLastErrors() === false);

        return $date->format('Y-m-d');
    }

    private function time(string $value): ?string
    {
        $this->validateReport($value === '' || preg_match('/\A(?:(?:[01]\d|2[0-3]):[0-5]\d|24:00)\z/', $value) === 1);

        return $value === '' ? null : $value;
    }

    private function nameKey(string $first, string $last): string
    {
        return $this->normalize($first)."\n".$this->normalize($last);
    }

    private function normalize(string $value): string
    {
        $value = class_exists(\Normalizer::class) ? \Normalizer::normalize($value) ?: $value : $value;

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value)));
    }

    private function validateReport(bool $valid): void
    {
        abort_unless($valid, 502, 'Der WebUntis-Bericht konnte für diese Klasse und dieses Schuljahr nicht eindeutig ausgewertet werden.');
    }
}
