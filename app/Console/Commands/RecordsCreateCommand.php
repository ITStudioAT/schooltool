<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Services\RecordsCreateService;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Throwable;

class RecordsCreateCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'records:create
        {--bootstrap-super-admin= : Set up the first administrator for an exact local school ID}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create Records in some tables';

    /**
     * Execute the console command.
     */
    public function handle(RecordsCreateService $service): int
    {
        if ($this->option('bootstrap-super-admin') !== null) {
            return $this->bootstrapLocalSuperAdmin($service);
        }

        $this->output->write("\033c");

        $this->info('🚀 Starting records initialization...');
        $this->line('..................................................');

        $this->info('▶ INIT RECORDS');
        $service->initRecords();
        $this->info('✅ Init Records checked');
        $this->line('..................................................');

        $this->info('🏁 Records created!');

        return self::SUCCESS;
    }

    private function bootstrapLocalSuperAdmin(RecordsCreateService $service): int
    {
        if (! app()->environment(['local', 'testing']) || ! $this->input->isInteractive()) {
            $this->error('Die manuelle Ersteinrichtung benötigt eine interaktive lokale Konsole.');

            return self::FAILURE;
        }

        $id = $this->option('bootstrap-super-admin');
        $school = ctype_digit((string) $id) ? School::find((int) $id) : null;
        if (! $school) {
            $this->error('Die angegebene aktive Schule wurde nicht gefunden. Initialisieren Sie neue lokale Schulstammdaten zuerst mit records:create.');

            return self::FAILURE;
        }

        $identity = Validator::make([
            'email' => mb_strtolower(trim((string) $this->ask('E-Mail-Adresse des ersten Superadmins'))),
            'first_name' => trim((string) $this->ask('Vorname')),
            'last_name' => trim((string) $this->ask('Nachname')),
        ], [
            'email' => ['required', 'email', 'max:255'],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
        ]);
        if ($identity->fails()) {
            $this->error('Name oder E-Mail-Adresse ist ungültig.');

            return self::FAILURE;
        }

        if (! $this->confirm("Erstes Superadmin-Konto für {$identity->validated()['email']} in {$school->long_name} (Nr. {$school->id}) anlegen?")) {
            return self::FAILURE;
        }

        try {
            $password = $this->secret('Passwort aus dem Passwortmanager eingeben', false);
            $confirmation = $this->secret('Passwort wiederholen', false);
        } catch (Throwable) {
            $this->error('In dieser Konsole ist keine verdeckte Passworteingabe verfügbar.');

            return self::FAILURE;
        }
        if (! is_string($password) || ! is_string($confirmation) || ! hash_equals($password, $confirmation)) {
            $this->error('Die verdeckten Passworteingaben stimmen nicht überein.');

            return self::FAILURE;
        }

        try {
            $service->bootstrapLocalSuperAdmin($school->id, $identity->validated(), $password);
        } catch (DomainException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable) {
            $this->error('Das lokale Konto konnte nicht angelegt werden. Prüfen Sie die Schulstammdaten.');

            return self::FAILURE;
        }

        $this->info('Bestätigen Sie Ihre E-Mail-Adresse und richten Sie beim Login die Authenticator-App ein.');

        return self::SUCCESS;
    }
}
