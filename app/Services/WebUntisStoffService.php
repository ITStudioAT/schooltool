<?php

namespace App\Services;

use App\Models\User;
use Closure;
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
        return $this->runBrowser($user, $schoolUrl, $lesson, $mode, $socket);
    }

    /** @param array{className: string, from: string, until: string} $scope */
    public function readAbsences(User $user, string $schoolUrl, array $scope, #[\SensitiveParameter] ?array $login = null, ?Closure $progress = null, bool $checkOnly = false): array
    {
        return $this->runBrowser($user, $schoolUrl, [...$scope, 'login' => $login, 'checkOnly' => $checkOnly], '--absence-report', progress: $progress);
    }

    public function readOpenLessons(User $user, string $schoolUrl, #[\SensitiveParameter] ?array $login = null): array
    {
        return $this->runBrowser($user, $schoolUrl, ['login' => $login], '--open-lessons');
    }

    public function readCourseStatus(User $user, string $schoolUrl, array $scopes, #[\SensitiveParameter] ?array $login = null, bool $includeOpenEntries = false): array
    {
        return $this->runBrowser($user, $schoolUrl, compact('scopes', 'login', 'includeOpenEntries'), '--course-status');
    }

    private function runBrowser(User $user, string $schoolUrl, #[\SensitiveParameter] array $input, ?string $mode, ?string $socket = null, ?Closure $progress = null): array
    {
        $appData = getenv('LOCALAPPDATA');
        $report = $mode === '--absence-report';
        $openLessons = $mode === '--open-lessons';
        $courseStatus = $mode === '--course-status';
        $online = $mode !== null && ! $report && ! $openLessons && ! $courseStatus;
        $root = ! $online && PHP_OS_FAMILY === 'Windows' && is_string($appData)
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
            if ($online) {
                $environment['PLAYWRIGHT_BROWSERS_PATH'] = storage_path('app/private/webuntis-browser-runtime/browsers');
                $environment['SCHOOLTOOL_WEBUNTIS_PLAYWRIGHT'] = storage_path('app/private/webuntis-browser-runtime/node_modules/playwright');
            }
            if ($mode !== null) {
                $command[] = $mode;
                if ($socket !== null) {
                    $command[] = $socket;
                }
            }
            $process = new Process(
                $command,
                base_path(),
                $environment,
                json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                timeout: $report ? 270 : 160,
            );

            $previousLimit = (int) ini_get('max_execution_time');
            try {
                set_time_limit($report ? 280 : 170);
                $progress?->__invoke('browser');
                $process->run($progress === null ? null : static function (string $type, string $output) use ($progress): void {
                    static $pending = '';
                    if ($type !== Process::ERR) {
                        return;
                    }
                    $pending .= $output;
                    while (($newline = strpos($pending, "\n")) !== false) {
                        $line = rtrim(substr($pending, 0, $newline), "\r");
                        $pending = substr($pending, $newline + 1);
                        if (preg_match('/\Awebuntis-progress:(connect|login|report|download|inbox|decisions)\z/', $line, $match) === 1) {
                            $progress($match[1]);
                        }
                    }
                });
            } catch (ProcessTimedOutException) {
                return ['ok' => false, 'message' => match (true) {
                    $openLessons => 'WebUntis hat die offenen Stunden nicht rechtzeitig geliefert. Bitte erneut versuchen.',
                    $courseStatus => 'WebUntis hat den Kursstatus nicht rechtzeitig geliefert. Bitte erneut versuchen.',
                    $report => 'WebUntis hat den Bericht nicht rechtzeitig geliefert. Bitte erneut versuchen.',
                    default => 'WebUntis hat die Übertragung nicht rechtzeitig bestätigt. Bitte erneut versuchen.',
                }];
            } catch (RuntimeException) {
                return ['ok' => false, 'message' => 'Der WebUntis-Browser konnte nicht gestartet werden.'];
            } finally {
                set_time_limit($previousLimit);
            }

            $result = json_decode($process->getOutput(), true);
            if ($process->isSuccessful() && ($result['ok'] ?? null) === true) {
                if ($courseStatus) {
                    $openEntries = $result['openEntries'] ?? null;
                    if (is_array($result['statuses'] ?? null) && (! $input['includeOpenEntries']
                        || (is_string($openEntries['from'] ?? null) && is_array($openEntries['headers'] ?? null)
                            && is_array($openEntries['rows'] ?? null)))) {
                        return ['ok' => true, 'statuses' => $result['statuses'], 'openEntries' => $openEntries];
                    }

                    return ['ok' => false, 'message' => 'WebUntis hat keine lesbaren Kursstatus geliefert.'];
                }
                if ($openLessons) {
                    if (is_string($result['from'] ?? null) && is_array($result['headers'] ?? null) && is_array($result['rows'] ?? null)) {
                        return ['ok' => true, 'from' => $result['from'], 'headers' => $result['headers'], 'rows' => $result['rows']];
                    }

                    return ['ok' => false, 'message' => 'WebUntis hat keine lesbare Stundenliste geliefert.'];
                }

                if ($report && isset($input['decisions'])) {
                    return [
                        'ok' => true,
                        'confirmed' => is_array($result['confirmed'] ?? null) ? $result['confirmed'] : [],
                        'notifications' => is_array($result['notifications'] ?? null) ? $result['notifications'] : [],
                    ];
                }
                if ($report && ! ($input['checkOnly'] ?? false)) {
                    $csv = is_string($result['report'] ?? null) ? base64_decode($result['report'], true) : false;

                    return is_string($csv) && $csv !== ''
                        ? ['ok' => true, 'csv' => $csv, 'inbox' => is_array($result['inbox'] ?? null) ? $result['inbox'] : null, 'reasons' => $result['reasons'] ?? null]
                        : ['ok' => false, 'message' => 'WebUntis hat keinen lesbaren Bericht geliefert.'];
                }

                return $report ? ['ok' => true, 'reasons' => $result['reasons'] ?? null] : ['ok' => true];
            }
            if (($result['ok'] ?? null) === false && is_string($result['message'] ?? null) && mb_strlen($result['message']) <= 450) {
                $failure = [
                    'ok' => false,
                    'status' => ($result['status'] ?? null) === 'login_required' ? 'login_required' : 'failed',
                    'message' => $result['message'],
                ];
                if (($report || $openLessons || $courseStatus) && $failure['status'] === 'login_required'
                    && is_string($result['publicKey'] ?? null) && is_string($result['privateKey'] ?? null)) {
                    $failure['publicKey'] = $result['publicKey'];
                    $failure['privateKey'] = $result['privateKey'];
                }

                return $failure;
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
