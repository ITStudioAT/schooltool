<?php

declare(strict_types=1);

/**
 * Reject recognized credentials introduced anywhere in a commit range.
 */
$options = getopt('', ['base:', 'head::']);
$base = trim((string) ($options['base'] ?? ''));
$head = trim((string) ($options['head'] ?? 'HEAD'));

if ($base === '') {
    fwrite(STDERR, "Missing required --base=<git-sha> argument.\n");

    exit(2);
}

/**
 * @param  array<int, string>  $command
 */
function runGit(array $command): string
{
    $process = proc_open(
        ['git', ...$command],
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
    );

    if (! is_resource($process)) {
        fwrite(STDERR, "Unable to start git.\n");

        exit(2);
    }

    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $exitCode = proc_close($process);
    if ($exitCode !== 0) {
        fwrite(STDERR, trim((string) $error)."\n");

        exit(2);
    }

    return (string) $output;
}

$base = trim(runGit(['rev-parse', '--verify', '--end-of-options', "{$base}^{commit}"]));
$head = trim(runGit(['rev-parse', '--verify', '--end-of-options', "{$head}^{commit}"]));

$commits = array_values(array_filter(array_map(
    'trim',
    explode("\n", runGit(['rev-list', '--reverse', "{$base}..{$head}"]))
)));

$findings = [];
$patterns = [
    'Laravel APP_KEY' => '/^\+(?!\+\+)\s*APP_KEY\s*[:=]\s*["\']?(?:base64:)?[A-Za-z0-9+\/=]{20,}["\']?\s*$/m',
    'Private key' => '/^\+(?!\+\+)(?:\s*["\']?)-----BEGIN (?:RSA |EC |DSA |OPENSSH |ENCRYPTED |PGP )?PRIVATE KEY(?: BLOCK)?-----/m',
    'GitHub token' => '/^\+(?!\+\+).*?\b(?:gh[pousr]_[A-Za-z0-9]{36,}|github_pat_[A-Za-z0-9_]{40,})\b/m',
    'Cloud access key' => '/^\+(?!\+\+).*?\b(?:AKIA|ASIA)[A-Z0-9]{16}\b/m',
    'Service token' => '/^\+(?!\+\+).*?\b(?:xox[baprs]-[A-Za-z0-9-]{15,}|sk-(?:proj-|ant-)?[A-Za-z0-9_-]{24,}|sk_live_[A-Za-z0-9]{16,}|AIza[A-Za-z0-9_-]{35})\b/m',
    'API credential' => '/^\+(?!\+\+)\s*(?:export\s+)?["\']?[A-Z][A-Z0-9_]*(?:API_KEY|API_TOKEN|ACCESS_TOKEN|CLIENT_SECRET|SECRET_ACCESS_KEY)["\']?\s*[:=]\s*["\']?(?!example\b|placeholder\b|changeme\b|your[_-]|test[_-]|dummy[_-])[A-Za-z0-9+\/_.=-]{24,}["\']?\s*,?\s*$/mi',
];

foreach ($commits as $commit) {
    $patch = runGit([
        'show',
        '--format=',
        '--no-ext-diff',
        '--unified=0',
        '--no-renames',
        '--diff-merges=first-parent',
        $commit,
    ]);

    foreach ($patterns as $kind => $pattern) {
        if (preg_match($pattern, $patch) === 1) {
            $findings[$kind][] = substr($commit, 0, 12);
        }
    }
}

if ($findings !== []) {
    foreach ($findings as $kind => $commitsWithFindings) {
        fwrite(STDERR, 'Potential '.$kind.' introduced in commit(s): '.implode(', ', $commitsWithFindings).".\n");
    }
    fwrite(STDERR, "Values were intentionally not printed.\n");

    exit(1);
}

fwrite(STDOUT, 'No recognized credentials were introduced in the scanned commit range.'.PHP_EOL);
