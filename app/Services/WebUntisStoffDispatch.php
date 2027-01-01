<?php

namespace App\Services;

use App\Jobs\TransferWebUntisStoff;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseDate;
use App\Models\TeachingSchoolHour;
use App\Models\User;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class WebUntisStoffDispatch
{
    public const QUEUE = 'webuntis-stoff';

    public function __construct(private WebUntisStoffService $browser) {}

    public function snapshot(TeachingCourseDate $date): array
    {
        $course = $date->teachingCourse;
        abort_unless($course instanceof TeachingCourse, 409);
        $hours = array_values(array_unique(array_diff(array_map('intval', $date->hours ?? []), $date->cancelledHours())));
        sort($hours);
        abort_if(array_intersect(['free', 'entfaellt'], $date->status ?? []) || $hours === [], 422,
            'Für diesen Termin gibt es keine reguläre Stunde zur Übertragung.');

        $times = TeachingSchoolHour::query()
            ->where('school_id', $course->school_id)
            ->where('schoolyear_id', $course->schoolyear_id)
            ->whereIn('hour', $hours)
            ->get(['hour', 'from', 'until'])->groupBy('hour');
        $periods = [];
        foreach ($hours as $hour) {
            $matches = $times->get($hour);
            abort_unless($matches?->count() === 1, 422, 'Die Schulzeiten dieses Termins sind nicht eindeutig hinterlegt.');
            $period = $matches->first();
            $periods[] = ['hour' => $hour, 'start' => substr($period->from, 0, 5), 'end' => substr($period->until, 0, 5)];
        }

        $code = mb_strtolower(trim((string) $course->school?->short_name));
        $url = config('services.webuntis.schools', [])[$code] ?? null;
        abort_unless(is_string($url), 422, 'Für die Schule dieses Kurses ist kein WebUntis-Ziel eingerichtet.');

        $formatted = preg_replace('/<br\s*\/?>|<\/(?:div|h[1-6]|li|p|pre|blockquote)>/i', "\n", $date->content);
        $text = html_entity_decode(strip_tags($formatted ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lesson = [
            'title' => $course->title,
            'classes' => $course->classes ?? [],
            'date' => $date->date?->format('Y-m-d'),
            'periods' => $periods,
            'text' => trim(preg_replace('/\n{3,}/', "\n\n", str_replace("\u{00a0}", ' ', $text)) ?? ''),
        ];

        return [
            'url' => $url, 'lesson' => $lesson,
            'revision' => hash('sha256', json_encode([$course->id, $course->user_id, $course->school_id, $course->schoolyear_id, $url, $lesson, $date->content], JSON_THROW_ON_ERROR)),
        ];
    }

    public function start(User $user, TeachingCourseDate $date, string $revision): array
    {
        $key = $this->key($user->id, $date->id);
        $cache = Cache::store('file');
        $store = $cache instanceof Repository ? $cache->getStore() : null;
        abort_unless($store instanceof LockProvider, 503, 'Der WebUntis-Auftragsstatus ist momentan nicht verfügbar.');
        $lock = $store->lock($key.':start', 10);
        abort_unless($lock->get(), 409, 'Die WebUntis-Übertragung wird bereits vorbereitet.');

        try {
            $status = $this->read($key);
            if ($status && in_array($status['state'], ['checking', 'queued', 'running'], true) && $status['at'] > time() - 900) {
                abort_if($status['revision'] !== $revision, 409, 'Für diesen Termin läuft bereits eine WebUntis-Übertragung. Bitte danach erneut versuchen.');

                return $this->status($user->id, $date->id);
            }

            $id = (string) Str::uuid();
            $this->write($key, $id, $revision, 'checking', 'Die WebUntis-Anmeldung wird geprüft.');
            try {
                Bus::dispatch(new TransferWebUntisStoff($user->id, $date->id, $id, $revision, true));
            } catch (Throwable $exception) {
                $this->finish($user->id, $date->id, $id, $revision, 'failed', 'Die Prüfung konnte nicht in die Warteschlange aufgenommen werden.');
                throw $exception;
            }

            return $this->status($user->id, $date->id);
        } finally {
            $lock->release();
        }
    }

    public function process(TransferWebUntisStoff $job): void
    {
        $current = $this->read($this->key($job->userId, $job->dateId));
        if (($current['id'] ?? null) !== $job->operation || $current['state'] !== ($job->prepare ? 'checking' : 'queued')) {
            return;
        }
        $user = User::query()->find($job->userId);
        $date = TeachingCourseDate::query()->with('teachingCourse.school')->find($job->dateId);
        $course = $date?->teachingCourse;
        if (! WebUntisStoffService::onlineAvailable() || ! $user || ! $course
            || (int) $course->user_id !== $job->userId || (int) $course->school_id !== (int) $user->school_id
            || (int) $course->schoolyear_id !== (int) $user->schoolyear_id
            || ! $user->hasAnyRole(['admin', 'teaching_admin', 'teacher'])) {
            $this->finish($job->userId, $job->dateId, $job->operation, $job->revision, 'failed', 'Die Kurszuordnung konnte nicht bestätigt werden.');

            return;
        }
        $snapshot = $this->snapshot($date);
        if (! hash_equals($job->revision, $snapshot['revision'])) {
            $this->finish($job->userId, $job->dateId, $job->operation, $job->revision, 'failed', 'Der Termin oder Stoff wurde geändert. Bitte erneut übertragen.');

            return;
        }

        $socket = $job->prepare ? $this->socket($job->operation) : null;
        if (! $job->prepare) {
            $this->finish($job->userId, $job->dateId, $job->operation, $job->revision, 'running', 'Der Stoff wird an WebUntis übertragen.');
        }
        try {
            $result = $this->browser->run($user, $snapshot['url'], $snapshot['lesson'], $job->prepare ? '--online-prepare' : '--online-transfer', $socket);
        } finally {
            if ($socket !== null && file_exists($socket) && filetype($socket) === 'socket') {
                unlink($socket);
            }
        }

        if ($result['ok'] && $job->prepare) {
            $this->finish($job->userId, $job->dateId, $job->operation, $job->revision, 'queued', 'Die Stoffübertragung ist eingereiht.');
            Bus::dispatch(new TransferWebUntisStoff($job->userId, $job->dateId, $job->operation, $job->revision, false));

            return;
        }

        $state = $result['ok'] ? 'saved' : (($result['status'] ?? null) === 'login_required' ? 'login_required' : 'failed');
        $message = $result['ok'] ? 'Stoff in Schooltool und WebUntis gespeichert.' : ($result['message'] ?? 'Die WebUntis-Übertragung konnte nicht bestätigt werden.');
        $this->finish($job->userId, $job->dateId, $job->operation, $job->revision, $state, $message);
    }

    public function status(int $userId, int $dateId, bool $frame = false, bool $preferForm = false): array
    {
        $status = $this->read($this->key($userId, $dateId));
        if (! $status) {
            return ['state' => 'idle'];
        }

        $public = $this->publicStatus($status);
        if ($status['state'] === 'checking') {
            $socket = $this->activeSocket($status['id']);
            $public['loginReady'] = $socket !== null;
            if ($frame) {
                $public['login'] = $socket === null ? null : $this->relay($socket, $preferForm ? 'form' : 'frame');
            }
        }

        return $public;
    }

    public function input(int $userId, int $dateId, string $id, array $action): bool
    {
        $status = $this->read($this->key($userId, $dateId));
        abort_unless(($status['id'] ?? null) === $id && $status['state'] === 'checking', 409, 'Diese Anmeldung ist nicht mehr aktiv.');

        $socket = $this->activeSocket($id);

        return $socket !== null && $this->relay($socket, 'input', $action) !== null;
    }

    public function finish(int $userId, int $dateId, string $id, string $revision, string $state, string $message): void
    {
        $key = $this->key($userId, $dateId);
        if (($this->read($key)['id'] ?? null) === $id) {
            $this->write($key, $id, $revision, $state, $message);
        }
    }

    private function key(int $userId, int $dateId): string
    {
        return "webuntis-stoff:$userId:$dateId";
    }

    private function read(string $key): ?array
    {
        return Cache::store('file')->get($key);
    }

    private function write(string $key, string $id, string $revision, string $state, string $message): void
    {
        Cache::store('file')->put($key, compact('id', 'revision', 'state', 'message') + ['at' => time()], now()->addDay());
    }

    private function publicStatus(array $status): array
    {
        return array_intersect_key($status, array_flip(['id', 'state', 'message']));
    }

    private function socket(string $id): string
    {
        abort_unless(Str::isUuid($id), 404);

        return rtrim(sys_get_temp_dir(), '/').'/schooltool-untis-'.$id.'.sock';
    }

    private function activeSocket(string $id): ?string
    {
        $socket = $this->socket($id);
        clearstatcache(true, $socket);

        return file_exists($socket) && filetype($socket) === 'socket' ? $socket : null;
    }

    private function relay(string $socket, string $endpoint, ?array $action = null): ?array
    {
        $curl = curl_init('http://localhost/'.$endpoint);
        $options = [
            CURLOPT_UNIX_SOCKET_PATH => $socket,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_TIMEOUT_MS => 4500,
        ];
        if ($action !== null) {
            $options += [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($action, JSON_THROW_ON_ERROR),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            ];
        }
        curl_setopt_array($curl, $options);
        $body = curl_exec($curl);
        $code = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        return $code === 200 && is_string($body) ? json_decode($body, true) : null;
    }
}
