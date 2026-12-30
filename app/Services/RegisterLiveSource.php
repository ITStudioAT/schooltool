<?php

namespace App\Services;

use App\Models\School;
use Illuminate\Support\Facades\Log;
use JsonException;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class RegisterLiveSource
{
    public const array TABLES = ['registers', 'register_dates', 'register_date_bookings'];

    public const array USER_FIELDS = [
        'id', 'school_id', 'register_id', 'email', 'first_name', 'last_name', 'phone', 'is_active',
    ];

    public const array SETTING_COLUMNS = [
        'register_visible_admin', 'register_visible_user', 'register_user_comming_soon',
    ];

    private const int MAX_SNAPSHOT_BYTES = 16 * 1024 * 1024;

    private const int TIMEOUT_SECONDS = 120;

    public function snapshot(School $school): array
    {
        $request = base64_encode(json_encode([
            'school' => [
                'id' => (int) $school->id,
                'short_name' => (string) $school->short_name,
                'long_name' => (string) $school->long_name,
            ],
        ], JSON_THROW_ON_ERROR));

        $process = new Process([
            'powershell.exe', '-NoProfile', '-NonInteractive', '-File',
            base_path('scripts/register-live-read.ps1'), '-Request', $request,
        ], base_path(), RestaurantLiveSource::processEnvironment(), null, self::TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new RuntimeException('Der geschützte Live-Lesezugriff hat zu lange gedauert. Es wurden keine Daten übernommen.');
        }

        $output = $process->getOutput();
        if (! $process->isSuccessful() || strlen($output) > self::MAX_SNAPSHOT_BYTES) {
            // Never forward raw stdout/stderr or remote exception messages: they may contain school data.
            $errorOutput = str_replace("\0", '', $process->getErrorOutput());
            $classifications = [
                'execution_policy' => 'PSSecurityException|running scripts is disabled|ExecutionPolicy',
                'arguments' => 'ParameterBindingException|NamedParameterNotFound|PositionalParameterNotFound',
                'syntax' => 'ParserError',
                'file' => 'Cannot find path|FileNotFoundException',
                'ssh_auth' => 'Permission denied|Load key|Host key verification failed',
            ];
            $errorKinds = [];
            foreach ($classifications as $kind => $pattern) {
                if (preg_match('/'.$pattern.'/i', $errorOutput) === 1) {
                    $errorKinds[] = $kind;
                }
            }
            Log::warning('Register live reader process failed', [
                'exit_code' => $process->getExitCode(),
                'stderr_bytes' => strlen($process->getErrorOutput()),
                'stdout_bytes' => strlen($output),
                'error_kinds' => $errorKinds,
            ]);

            $stages = [
                'bootstrap' => 'Initialisierung',
                'read_only_connection' => 'geschützte Leseverbindung',
                'schema' => 'Datenbankschema',
                'school_identity' => 'Schulidentität',
                'register_rows' => 'Registerdaten',
                'register_integrity' => 'Referenzprüfung der Registerdaten',
                'schoolyears' => 'Schuljahre',
                'users' => 'Benutzerzuordnungen',
                'settings' => 'Moduleinstellungen',
                'encoding' => 'Übertragungsgröße',
            ];
            if (preg_match('/Register read-only export failed at ([a-z_]+);/', $errorOutput, $match) === 1
                && isset($stages[$match[1]])) {
                throw new RuntimeException('Der Live-Lesezugriff wurde im Schritt „'.$stages[$match[1]].'“ blockiert. Es wurden keine Daten übernommen.');
            }

            $localStages = [
                'configuration' => 'lokale SSH-Konfiguration',
                'program' => 'lokales Exportprogramm',
                'ssh' => 'SSH-Verbindung',
            ];
            if (preg_match('/Register local read failed at ([a-z_]+)\./', $errorOutput, $match) === 1
                && isset($localStages[$match[1]])) {
                throw new RuntimeException('Der Live-Lesezugriff wurde im Schritt „'.$localStages[$match[1]].'“ blockiert. Es wurden keine Daten übernommen.');
            }

            throw new RuntimeException('Der geschützte Live-Lesezugriff ist fehlgeschlagen. SSH-Konfiguration und Schema prüfen; es wurden keine Daten übernommen.');
        }

        try {
            $snapshot = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Live hat keinen vollständigen Register-Snapshot geliefert. Es wurden keine Daten übernommen.');
        }

        if (! is_array($snapshot)
            || ($snapshot['school']['id'] ?? null) !== (int) $school->id
            || ! is_array($snapshot['tables'] ?? null)
            || ! is_array($snapshot['columns'] ?? null)
            || ! is_array($snapshot['schoolyears'] ?? null)
            || ! is_array($snapshot['users'] ?? null)
            || ! is_array($snapshot['settings'] ?? null)) {
            throw new RuntimeException('Live hat keinen vollständigen Register-Snapshot geliefert. Es wurden keine Daten übernommen.');
        }

        foreach (self::TABLES as $table) {
            if (! isset($snapshot['tables'][$table], $snapshot['columns'][$table])
                || ! is_array($snapshot['tables'][$table]) || ! is_array($snapshot['columns'][$table])) {
                throw new RuntimeException('Live hat keinen vollständigen Register-Snapshot geliefert. Es wurden keine Daten übernommen.');
            }
        }

        return $snapshot;
    }
}
