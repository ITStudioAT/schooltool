<?php

namespace App\Services;

use App\Jobs\RunLocalAbsenceWorkflow;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class LocalAbsenceWorkflow
{
    public function __construct(private WebUntisOpenAbsenceImport $webUntis, private LocalOutlookPilot $outlook) {}

    public function start(User $owner, string $className, #[\SensitiveParameter] ?array $login, ?Closure $progress, array $classes = [], bool $includeOutlook = true): array
    {
        $lock = Cache::store('file')->lock($this->key($owner).':start', 400);
        abort_unless($lock->get(), 409, 'Die Zugangsprüfung läuft bereits.');

        try {
            $current = $this->status($owner);
            if (in_array($current['stage'] ?? null, ['queued', 'webuntis', 'outlook'], true)) {
                return ['workflow' => $current];
            }

            $classes = $classes === [] ? [$className] : $classes;
            try {
                $webUntis = count($classes) === 1
                    ? $this->webUntis->run($owner, $className, $login, $progress, checkOnly: true)
                    : $this->webUntis->run($owner, $className, $login, $progress, checkOnly: true, checkClasses: $classes);
                $webUntisIssue = null;
            } catch (HttpExceptionInterface $exception) {
                if ($exception->getStatusCode() === 403) {
                    throw $exception;
                }
                $webUntis = [];
                $webUntisIssue = $exception->getMessage() ?: 'Der WebUntis-Zugang konnte nicht geprüft werden.';
            }
            if ($webUntis['ok'] ?? false) {
                $progress?->__invoke('webuntis_access_ok');
            }
            if (isset($webUntis['login'])) {
                return $webUntis;
            }
            if ($webUntisIssue !== null) {
                return ['access_failed' => [], 'message' => $webUntisIssue];
            }

            $accounts = $includeOutlook ? $this->outlook->accounts($owner) : [];

            $state = [
                'id' => (string) Str::uuid(),
                'class_name' => $className,
                'classes' => $classes,
                'stage' => 'queued',
                'completed' => ['WebUntis-Zugang geprüft.'],
            ];
            $this->save($owner, $state);
            try {
                RunLocalAbsenceWorkflow::dispatch(
                    $owner->id, $owner->school_id, $owner->schoolyear_id, $state['id'], $className,
                    hash('sha256', json_encode($accounts, JSON_THROW_ON_ERROR)), $classes, $includeOutlook,
                )
                    ->onQueue('default');
            } catch (Throwable $exception) {
                $this->save($owner, [...$state, 'stage' => 'failed', 'message' => 'Der Auftrag konnte nicht in die Warteschlange gestellt werden.']);
                throw $exception;
            }

            return ['workflow' => $state];
        } finally {
            $lock->release();
        }
    }

    public function status(User $owner): ?array
    {
        $data = Cache::store('file')->get($this->key($owner));

        return is_string($data) ? json_decode(Crypt::decryptString($data), true, flags: JSON_THROW_ON_ERROR) : null;
    }

    public function save(User $owner, array $state): void
    {
        abort_unless(Cache::store('file')->put($this->key($owner), Crypt::encryptString(json_encode($state, JSON_THROW_ON_ERROR)), now()->addMinutes(30)), 503);
    }

    private function key(User $owner): string
    {
        return 'local-absence-workflow:'.$owner->id.':'.$owner->school_id.':'.$owner->schoolyear_id;
    }
}
