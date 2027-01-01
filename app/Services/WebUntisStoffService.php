<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class WebUntisStoffService
{
    public function __construct(private Filesystem $files) {}

    public static function onlineAvailable(): bool
    {
        return app()->isProduction() && PHP_OS_FAMILY === 'Linux'
            && is_file(storage_path('app/private/webuntis-browser-runtime/ready'));
    }

    /**
     * @param  array{title: string, classes: array, date: ?string, periods: list<array{hour: int, start: string, end: string}>, text: string}  $lesson
     * @return array{ok: bool, status?: string, message?: string}
     */
    public function run(User $user, string $schoolUrl, array $lesson, ?string $mode = null, ?string $socket = null): array
    {
        $appData = getenv('LOCALAPPDATA');
        $root = $mode === null && PHP_OS_FAMILY === 'Windows' && is_string($appData)
            ? $appData.'/Schooltool/WebUntisStoff'
            : storage_path('app/private/webuntis-stoff');
        $profileKey = hash('sha256', implode("\n", [base_path(), $user->getKey(), $user->school_id, $schoolUrl, (string) $user->email]));
        $directory = $root.'/'.$profileKey;
        $this->files->ensureDirectoryExists($directory, 0700, true);

        $lock = @fopen($directory.'/stoff.lock', 'c');
        abort_if($lock === false, 503, 'Das WebUntis-Browserprofil ist momentan nicht verfügbar.');

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                return ['ok' => false, 'status' => 'busy', 'message' => 'Eine WebUntis-Aktion läuft bereits.'];
            }
            $environment = $this->processEnvironment();
            $command = ['node', base_path('scripts/local-webuntis-stoff.cjs'), $schoolUrl, $directory.'/browser'];
            if ($mode !== null) {
                $environment['PLAYWRIGHT_BROWSERS_PATH'] = storage_path('app/private/webuntis-browser-runtime/browsers');
                $environment['SCHOOLTOOL_WEBUNTIS_PLAYWRIGHT'] = storage_path('app/private/webuntis-browser-runtime/node_modules/playwright');
                $command[] = $mode;
                if ($socket !== null) {
                    $command[] = $socket;
                }
            }
            $process = new Process(
                $command,
                base_path(),
                $environment,
                json_encode($lesson, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                timeout: 160,
            );

            try {
                set_time_limit(170);
                $process->run();
            } catch (ProcessTimedOutException) {
                return ['ok' => false, 'message' => 'WebUntis hat die Übertragung nicht rechtzeitig bestätigt. Bitte erneut versuchen.'];
            } catch (RuntimeException) {
                return ['ok' => false, 'message' => 'Der WebUntis-Browser konnte nicht gestartet werden.'];
            }

            $result = json_decode($process->getOutput(), true);
            if ($process->isSuccessful() && ($result['ok'] ?? null) === true) {
                return ['ok' => true];
            }
            if (($result['ok'] ?? null) === false && is_string($result['message'] ?? null) && mb_strlen($result['message']) <= 450) {
                return [
                    'ok' => false,
                    'status' => ($result['status'] ?? null) === 'login_required' ? 'login_required' : 'failed',
                    'message' => $result['message'],
                ];
            }

            return ['ok' => false, 'message' => 'Der WebUntis-Browser hat keine Rückmeldung geliefert.'];
        } finally {
            fclose($lock);
        }
    }

    /** @return array<string, string|false> */
    private function processEnvironment(): array
    {
        $needed = [
            'APPDATA', 'COMSPEC', 'HOMEDRIVE', 'HOMEPATH', 'LOCALAPPDATA', 'PATH', 'PATHEXT',
            'PROGRAMDATA', 'PROGRAMFILES', 'PROGRAMFILES(X86)', 'PROGRAMW6432', 'SYSTEMDRIVE',
            'SYSTEMROOT', 'TEMP', 'TMP', 'USERDOMAIN', 'USERNAME', 'USERPROFILE', 'WINDIR',
            'DISPLAY', 'HOME', 'LANG', 'TMPDIR', 'WAYLAND_DISPLAY', 'XAUTHORITY', 'XDG_CACHE_HOME', 'XDG_CONFIG_HOME',
            'XDG_RUNTIME_DIR',
        ];
        $processVariables = getenv();
        $permitted = array_filter(
            $processVariables,
            fn (string $key): bool => in_array(strtoupper($key), $needed, true),
            ARRAY_FILTER_USE_KEY,
        );
        $keys = array_keys(array_merge($_SERVER, $_ENV, $processVariables));

        // Symfony may omit OS variables from the defaults for PHP's HTTP server.
        return $permitted + array_fill_keys($keys, false);
    }
}
