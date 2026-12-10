<?php

declare(strict_types=1);

/**
 * Reject recognized credentials introduced anywhere in a commit range.
 */
$options = getopt('', ['base:', 'head:', 'history', 'max-commits:']);
$base = trim((string) ($options['base'] ?? ''));
$head = trim((string) ($options['head'] ?? 'HEAD'));
$history = array_key_exists('history', $options);
$maximum = filter_var($options['max-commits'] ?? 250, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5000]]);

if ($history === ($base !== '') || $maximum === false || (! $history && isset($options['max-commits']))) {
    fwrite(STDERR, "Choose --base=<git-sha> or --history [--max-commits=250], optionally with --head=<git-sha>.\n");

    exit(2);
}

/**
 * @param  array<int, string>  $command
 */
function runGit(array $command): string
{
    $process = proc_open(
        ['git', '--no-replace-objects', ...$command],
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
        ],
        $pipes,
    );

    if (! is_resource($process)) {
        fwrite(STDERR, "Unable to start git.\n");

        exit(2);
    }

    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    $exitCode = proc_close($process);
    if ($exitCode !== 0) {
        fwrite(STDERR, "Git could not read the requested history. Details were suppressed.\n");

        exit(2);
    }

    return (string) $output;
}

$head = trim(runGit(['rev-parse', '--verify', '--end-of-options', "{$head}^{commit}"]));
$base = $history ? null : trim(runGit(['rev-parse', '--verify', '--end-of-options', "{$base}^{commit}"]));
$range = $history ? ['--max-count='.$maximum, $head] : [$base.'..'.$head];

$patterns = [
    'Laravel APP_KEY' => '/^\h*APP_KEY\h*[:=]\h*["\']?(?:base64:)?[A-Za-z0-9+\/=]{20,}["\']?\s*$/',
    'Private key' => '/^\h*["\']?-----BEGIN (?:RSA |EC |DSA |OPENSSH |ENCRYPTED |PGP )?PRIVATE KEY(?: BLOCK)?-----/',
    'GitHub token' => '/\b(?:gh[pousr]_[A-Za-z0-9]{36,}|github_pat_[A-Za-z0-9_]{40,})\b/',
    'Cloud access key' => '/\b(?:AKIA|ASIA)[A-Z0-9]{16}\b/',
    'Service token' => '/\b(?:xox[baprs]-[A-Za-z0-9-]{15,}|sk-(?:proj-|ant-)?[A-Za-z0-9_-]{24,}|sk_live_[A-Za-z0-9]{16,}|AIza[A-Za-z0-9_-]{35})\b/',
    'API credential' => '/^\h*(?:export\h+)?["\']?[A-Z][A-Z0-9_]*(?:API_KEY|API_TOKEN|ACCESS_TOKEN|CLIENT_SECRET|SECRET_ACCESS_KEY)["\']?\h*[:=]\h*["\']?(?!example\b|placeholder\b|changeme\b|your[_-]|test[_-]|dummy[_-])[A-Za-z0-9+\/_.=-]{24,}["\']?\h*,?\s*$/i',
    'Schooltool service credential' => '/^\h*(?:export\h+)?["\']?(?:APP_PREVIOUS_KEYS|AWS_ACCESS_KEY_ID|OVH_TEST_S3_ACCESS_KEY(?:_ID)?|OVH_TEST_S3_SECRET_ACCESS_KEY|CLOUDWAYS_API_ACCESS_TOKEN|DROPBOX_CLIENT_SECRET|POSTMARK_TOKEN|RESEND_KEY|(?:PUSHER|REVERB)_APP_SECRET|SLACK_BOT_USER_OAUTH_TOKEN)["\']?\h*(?:=>|[:=])\h*["\']?(?!(?:example|placeholder|changeme|your|test|dummy|sample)[_-])[A-Za-z0-9+\/_.=,-]{12,}["\']?\h*,?\s*$/i',
    'Schooltool database or mail credential' => '/^\h*(?:export\h+)?["\']?(?:DB_PASSWORD|CLOUDWAYS_DB_PASSWORD|LEGACY_RESTAURANT_(?:REMOTE_)?DB_PASSWORD|MAIL_PASSWORD|MEMCACHED_PASSWORD|REDIS_(?:INTEGRATION_)?PASSWORD)["\']?\h*(?:=>|[:=])\h*["\']?(?!(?:pest|phpunit|example|placeholder|changeme|your|test|dummy|sample)[_-])(?!(?:password|changeme|secret|example|placeholder|development|testing|laravel)["\',\s]*$)[A-Za-z0-9+\/_.=!@#$%&*-]{12,}["\']?\h*,?\s*$/i',
];

$process = proc_open(
    [
        'git',
        '--no-replace-objects',
        'log',
        '--patch',
        '--format=%x00%H',
        '--no-ext-diff',
        '--no-textconv',
        '--no-color',
        '--unified=0',
        '--no-renames',
        '--diff-merges=first-parent',
        '--reverse',
        '--root',
        ...$range,
        '--',
    ],
    [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
    ],
    $pipes,
);
if (! is_resource($process)) {
    fwrite(STDERR, "Could not start the historical Git scan.\n");
    exit(2);
}
fclose($pipes[0]);

$findings = [];
$commit = '';
$scanned = 0;
while (($line = fgets($pipes[1])) !== false) {
    if (preg_match('/^\x00([a-f0-9]{40,64})\r?\n$/D', $line, $match) === 1) {
        $commit = substr($match[1], 0, 12);
        $scanned++;
    } elseif ($commit !== '' && $line[0] === '+' && ! str_starts_with($line, '+++ ')) {
        $added = substr($line, 1);
        foreach ($patterns as $kind => $pattern) {
            if (preg_match($pattern, $added) === 1) {
                $findings[$kind][$commit] = true;
            }
        }
    }
}
fclose($pipes[1]);
if (proc_close($process) !== 0) {
    fwrite(STDERR, "The historical Git scan did not complete. Details were suppressed.\n");
    exit(2);
}

if ($findings !== []) {
    foreach ($findings as $kind => $commitsWithFindings) {
        fwrite(STDERR, 'Potential '.$kind.' introduced in commit(s): '.implode(', ', array_keys($commitsWithFindings)).".\n");
    }
    fwrite(STDERR, "Scanned {$scanned} commits. Values were intentionally not printed.\n");

    exit(1);
}

fwrite(STDOUT, "No recognized credentials were introduced in the scanned commit range ({$scanned} commits).\n");
