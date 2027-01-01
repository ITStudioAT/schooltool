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

        $recordStep = function (?string $step) use ($workflow, $owner, &$state): void {
            if (($state['action'] ?? null) === $step) {
                return;
            }
            $state['action'] = $step;
            $workflow->save($owner, $state);
        };

        $state['stage'] = 'webuntis';
        foreach ($classes as $index => $className) {
            $state['active_class'] = $className;
            $recordStep('prepare');
            $state['import'] = $webUntis->run($owner, $className,
                progress: $recordStep,
                includeInbox: $index === array_key_last($classes),
            );
            abort_if(isset($state['import']['login']), 409);
            $recordStep(null);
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
        if (! $owner->hasAnyRole($access->roleNamesForScope('admin_or_super_admin_access'))
            || ! hash_equals($this->accountFingerprint, hash('sha256', json_encode($outlook->accounts($owner), JSON_THROW_ON_ERROR)))) {
            $state['stage'] = 'done';
            $state['completed'][] = 'Die Outlook-Einstellungen haben sich geändert. Starte den E-Mail-Abruf bei Bedarf unter E-Mails.';
            $workflow->save($owner, $state);

            return;
        }

        $state['stage'] = 'outlook';
        $recordStep('outlook_prepare');
        $state['mailboxes'] = $outlook->parentMailForAll($owner, $administration, $classes, $recordStep);
        $recordStep(null);
        $openedSlots = array_column(array_filter($state['mailboxes'], fn (array $mailbox): bool => $mailbox['status'] === 'opened'), 'slot');
        if ($openedSlots !== []) {
            $postfach = count($openedSlots) === 1 ? 'Outlook-Postfach '.$openedSlots[0] : 'Outlook-Postfächer '.implode(', ', $openedSlots);
            $state['message'] = 'Offene Fehlzeiten sind gespeichert. Bitte melde dich für '.$postfach.' im Microsoft-Fenster an und starte den E-Mail-Abruf erneut.';
        }
        if (in_array('login_required', array_column($state['mailboxes'], 'status'), true)) {
            $state['message'] = trim(($state['message'] ?? '').' Weitere Anmeldungen kannst du unter E-Mails öffnen.');
        }
        foreach ($state['mailboxes'] as $mailbox) {
            $state['completed'][] = match ($mailbox['status']) {
                'ready' => 'Outlook-Postfach '.$mailbox['slot'].' ausgewertet.',
                'opened' => 'Microsoft-Anmeldung für Outlook-Postfach '.$mailbox['slot'].' geöffnet.',
                'login_required' => 'Outlook-Postfach '.$mailbox['slot'].': Bitte unter E-Mails bei Microsoft anmelden.',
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
