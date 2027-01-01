<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\AccessScopeService;
use App\Services\LocalAbsenceWorkflow;
use App\Services\LocalOutlookPilot;
use App\Services\WebUntisClassAdministration;
use App\Services\WebUntisOpenAbsenceImport;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RunLocalAbsenceWorkflow implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1600;

    public bool $failOnTimeout = true;

    public function __construct(
        public int $ownerId,
        public int $schoolId,
        public int $schoolyearId,
        public string $runId,
        public string $className,
        public string $accountFingerprint,
        public array $classes = [],
        public bool $includeOutlook = true,
    ) {}

    public function handle(LocalAbsenceWorkflow $workflow, WebUntisOpenAbsenceImport $webUntis, LocalOutlookPilot $outlook, WebUntisClassAdministration $administration, AccessScopeService $access): void
    {
        $owner = $this->owner();
        $state = $owner ? $workflow->status($owner) : null;
        if (! $owner || ($state['id'] ?? null) !== $this->runId || $state['stage'] !== 'queued') {
            return;
        }
        $classes = ($this->classes ?? []) ?: [$this->className];
        $includeOutlook = $this->includeOutlook ?? true;
        abort_unless(app()->isLocal() && ! $owner->isExplicitlyInactive()
            && array_diff($classes, $administration->headClasses($owner)) === [], 403);
        if ($includeOutlook) {
            abort_unless($owner->hasAnyRole($access->roleNamesForScope('admin_or_super_admin_access')), 403);
            abort_unless(hash_equals($this->accountFingerprint, hash('sha256', json_encode($outlook->accounts($owner), JSON_THROW_ON_ERROR))), 409);
        }

        $state['stage'] = 'webuntis';
        $workflow->save($owner, $state);
        foreach ($classes as $index => $className) {
            $state['active_class'] = $className;
            $state['action'] = 'prepare';
            $workflow->save($owner, $state);
            $state['import'] = $webUntis->run($owner, $className,
                progress: function (string $step) use ($workflow, $owner, &$state): void {
                    $state['action'] = $step;
                    $workflow->save($owner, $state);
                },
                includeInbox: $index === array_key_last($classes),
            );
            abort_if(isset($state['import']['login']), 409);
            $state['completed'][] = 'Fehlzeiten für '.$className.' aktualisiert.';
            $workflow->save($owner, $state);
        }
        $state['completed'][] = ($state['import']['inbox_checked'] ?? false)
            ? 'WebUntis-Mitteilungen geprüft und passende Inhalte gespeichert.'
            : 'WebUntis-Mitteilungen konnten nicht vollständig eingelesen werden.';
        unset($state['active_class'], $state['action']);

        if (! $includeOutlook) {
            $state['stage'] = 'done';
            $workflow->save($owner, $state);

            return;
        }
        $state['stage'] = 'outlook';
        $workflow->save($owner, $state);
        abort_unless(hash_equals($this->accountFingerprint, hash('sha256', json_encode($outlook->accounts($owner), JSON_THROW_ON_ERROR))), 409);
        $state['mailboxes'] = $outlook->parentMailForAll($owner, $administration, $classes);
        foreach ($state['mailboxes'] as $mailbox) {
            $state['completed'][] = match ($mailbox['status']) {
                'ready' => 'Outlook-Postfach '.$mailbox['slot'].' ausgewertet.',
                'partial' => 'Outlook-Postfach '.$mailbox['slot'].' teilweise gespeichert. Der Abrufzeitpunkt bleibt gespeichert.',
                'no_open_absences' => 'Outlook-Postfach '.$mailbox['slot'].': keine offenen Fehlzeiten in den geprüften Klassen.',
                default => 'Outlook-Postfach '.$mailbox['slot'].' konnte nicht vollständig ausgewertet werden.',
            };
            if ($mailbox['read_unverified'] ?? 0) {
                $state['completed'][] = 'Der Gelesen-Status konnte bei '.$mailbox['read_unverified'].' E-Mails im Outlook-Postfach '.$mailbox['slot'].' nicht bestätigt werden.';
            }
        }
        $state['stage'] = 'done';
        $workflow->save($owner, $state);
    }

    public function failed(?Throwable $exception): void
    {
        $owner = $this->owner();
        if ($owner === null) {
            return;
        }
        $workflow = app(LocalAbsenceWorkflow::class);
        $state = $workflow->status($owner);
        if (($state['id'] ?? null) === $this->runId) {
            $workflow->save($owner, [...$state, 'stage' => 'failed', 'message' => 'Der Hintergrundauftrag ist fehlgeschlagen. Prüfe die Zugänge und starte den Abruf erneut.']);
        }
    }

    private function owner(): ?User
    {
        return User::query()->where('school_id', $this->schoolId)->where('schoolyear_id', $this->schoolyearId)->find($this->ownerId);
    }
}
