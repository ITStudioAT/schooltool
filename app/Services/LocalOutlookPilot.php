<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class LocalOutlookPilot
{
    public function __construct(private Filesystem $files) {}

    /** @return list<?string> */
    public function accounts(User $owner): array
    {
        $file = $this->directory($owner).'/accounts.json';

        return $this->files->isFile($file) ? $this->files->json($file) : [];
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

    /** @return array{profile: string, email: string} */
    private function browserAccount(User $owner, string $email): array
    {
        return ['profile' => $this->directory($owner).'/profiles/'.hash('sha256', $email), 'email' => $email];
    }

    private function browserRequest(string $action, array $input): array
    {
        $environmentKeys = ['SYSTEMROOT', 'WINDIR', 'PATH', 'PATHEXT', 'COMSPEC', 'USERPROFILE', 'USERNAME', 'LOCALAPPDATA', 'APPDATA', 'TEMP', 'TMP', 'PROGRAMFILES', 'PROGRAMFILES(X86)', 'PROGRAMW6432', 'PROGRAMDATA'];
        $environment = array_fill_keys(array_keys(array_merge($_SERVER, $_ENV, getenv())), false);
        foreach ($environmentKeys as $key) {
            if (($value = getenv($key)) !== false) {
                $environment[$key] = $value;
            }
        }

        $process = new Process(['node', base_path('scripts/local-outlook-pilot.cjs'), $action], base_path(), $environment, timeout: 43);
        $process->setInput(json_encode($input, JSON_THROW_ON_ERROR));

        try {
            set_time_limit(48);
            $process->run();
        } catch (ProcessTimedOutException) {
            return ['status' => 'timeout'];
        } catch (RuntimeException) {
            return ['status' => 'unavailable'];
        }

        $result = json_decode($process->getOutput(), true);

        return $process->isSuccessful() && is_array($result) ? $result : ['status' => 'unavailable'];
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
