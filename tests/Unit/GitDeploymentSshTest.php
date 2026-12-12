<?php

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

function deploymentSshProcess(string $code, string $shell = 'powershell'): Process
{
    $setup = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
. $env:SCHOOLTOOL_SSH_TEST_HELPER
$env:SCHOOLTOOL_MAIN_SSH = 'sftp_schooltool_at@example.test'
$env:SCHOOLTOOL_MAIN_UNIX_USER = ''
$env:SCHOOLTOOL_MAIN_PATH = '/home/applications/main/public_html'
$env:SCHOOLTOOL_MAIN_KEY = Join-Path $env:SCHOOLTOOL_SSH_TEST_DIRECTORY 'id_test'
$env:SCHOOLTOOL_MAIN_KNOWN_HOSTS = Join-Path $env:SCHOOLTOOL_SSH_TEST_DIRECTORY 'known_hosts'
POWERSHELL;

    $directory = sys_get_temp_dir().'/schooltool-ssh-test-'.bin2hex(random_bytes(8));
    mkdir($directory);
    file_put_contents($directory.'/id_test', 'FAKE TEST KEY NEVER CONNECT');
    file_put_contents($directory.'/known_hosts', 'FAKE TEST HOST');

    try {
        $process = new Process(
            [$shell, '-NoProfile', '-NonInteractive', '-Command', $setup."\n".$code],
            dirname(__DIR__, 2),
            ['SCHOOLTOOL_SSH_TEST_HELPER' => dirname(__DIR__, 2).'/scripts/git_ssh_helpers.ps1', 'SCHOOLTOOL_SSH_TEST_DIRECTORY' => $directory, 'SCHOOLTOOL_SSH_TEST_PHP' => PHP_BINARY, 'SCHOOLTOOL_IGNORE_USER_SETTINGS' => '1'],
            timeout: 30,
        );
        $process->run();

        return $process;
    } finally {
        expect(str_starts_with($directory, sys_get_temp_dir().'/schooltool-ssh-test-'))->toBeTrue();
        (new Filesystem)->deleteDirectory($directory);
    }
}

beforeEach(function (): void {
    if (PHP_OS_FAMILY !== 'Windows') {
        $this->markTestSkipped('Windows-native PowerShell deployment helpers.');
    }
});

it('requires strict noninteractive key authentication and a canonical application path', function (): void {
    $process = deploymentSshProcess(<<<'POWERSHELL'
$target = Get-SchooltoolDeploymentTarget 'MAIN'
foreach ($required in @('BatchMode=yes', 'PasswordAuthentication=no', 'KbdInteractiveAuthentication=no', 'PreferredAuthentications=publickey', 'IdentitiesOnly=yes', 'StrictHostKeyChecking=yes', 'UpdateHostKeys=no', 'ForwardAgent=no', 'ClearAllForwardings=yes', 'GlobalKnownHostsFile=none')) {
    if ($target.Options -notcontains $required) { throw "Missing $required" }
}
if ($target.Options[0] -cne '-F' -or $target.Options[1] -cne 'none') { throw 'Inherited SSH configuration is not disabled.' }
if ((Get-SchooltoolRemoteGuard $target) -notmatch 'pwd -P') { throw 'Canonical directory guard missing.' }
Write-Output 'STRICT_AUTHENTICATION'
POWERSHELL);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('STRICT_AUTHENTICATION');
});

it('uses the shared main target and conventional per-device keys without environment variables', function (): void {
    $process = deploymentSshProcess(<<<'POWERSHELL'
foreach ($name in @('SSH', 'PATH', 'KEY', 'UNIX_USER', 'KNOWN_HOSTS')) {
    [Environment]::SetEnvironmentVariable("SCHOOLTOOL_MAIN_$name", $null, 'Process')
}
$env:SCHOOLTOOL_IGNORE_USER_SETTINGS = '1'
$env:USERPROFILE = $env:SCHOOLTOOL_SSH_TEST_DIRECTORY
$sshDirectory = Join-Path $env:USERPROFILE '.ssh'
[System.IO.Directory]::CreateDirectory($sshDirectory) | Out-Null
[System.IO.File]::WriteAllText((Join-Path $sshDirectory 'schooltool-main'), 'DEVICE KEY')
[System.IO.File]::WriteAllText((Join-Path $sshDirectory 'known_hosts'), 'VERIFIED HOST')
$target = Get-SchooltoolDeploymentTarget 'MAIN'
if ($target.Ssh -cne 'sftp_schooltool_at@165.227.156.99') { throw 'Shared main SSH target missing.' }
if ($target.User -cne 'hdhyrwwjyz' -or $target.Path -cne '/home/1486907.cloudwaysapps.com/hdhyrwwjyz/public_html') { throw 'Shared main identity missing.' }
$selectedKeys = @($target.Keys)
if ($selectedKeys.Count -ne 1 -or $selectedKeys[0] -cne (Join-Path $sshDirectory 'schooltool-main')) { throw 'Conventional device key not selected.' }
Write-Output 'PORTABLE_MAIN_TARGET'
POWERSHELL);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('PORTABLE_MAIN_TARGET');
});

it('starts the Windows SSH agent before opening a remote connection', function (): void {
    $process = deploymentSshProcess(<<<'POWERSHELL'
$script:started = $false
function Get-Service { [pscustomobject]@{ Status = 'Stopped' } }
function Start-Service { $script:started = $true }
function Get-SchooltoolSshExecutable { 'Mock-Ssh' }
function Mock-Ssh { $global:LASTEXITCODE = 0 }
Invoke-SchooltoolRemote (Get-SchooltoolDeploymentTarget 'MAIN') 'true'
if (-not $script:started) { throw 'SSH agent was not started.' }
Write-Output 'SSH_AGENT_STARTED'
POWERSHELL);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('SSH_AGENT_STARTED');
});

it('prefers native Windows OpenSSH including the 32 bit Sysnative redirect before PATH clients', function (): void {
    $process = deploymentSshProcess(<<<'POWERSHELL'
$env:WINDIR = 'C:\Windows'
function Test-Path { param($LiteralPath, $PathType); return $LiteralPath -like '*Sysnative*OpenSSH*' }
function Get-Command { throw 'PATH_CLIENT_MUST_NOT_WIN' }
foreach ($name in @('ssh', 'scp')) {
    $executable = Get-SchooltoolSshExecutable $name
    if ($executable -notlike "*Sysnative*OpenSSH*$name.exe") { throw 'Native OpenSSH not selected.' }
}
Write-Output 'NATIVE_OPENSSH'
POWERSHELL);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('NATIVE_OPENSSH');
});

it('rejects unsafe or incomplete deployment configuration before connecting', function (string $assignment): void {
    $process = deploymentSshProcess($assignment."\n".<<<'POWERSHELL'
try { Get-SchooltoolDeploymentTarget 'MAIN'; throw 'UNSAFE_CONFIGURATION_ACCEPTED' }
catch { if ($_.Exception.Message -eq 'UNSAFE_CONFIGURATION_ACCEPTED') { throw }; Write-Output 'REJECTED' }
POWERSHELL);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('REJECTED');
})->with([
    'missing key' => '$env:SCHOOLTOOL_MAIN_KEY = "C:/missing/schooltool-key"',
    'missing host trust' => '$env:SCHOOLTOOL_MAIN_KNOWN_HOSTS = "C:/missing/known_hosts"',
    'relative key' => '$env:SCHOOLTOOL_MAIN_KEY = "id_test"',
    'wrong account' => '$env:SCHOOLTOOL_MAIN_SSH = "schooltool-feature@example.test"',
    'unsafe unix owner' => '$env:SCHOOLTOOL_MAIN_UNIX_USER = "preview;whoami"',
    'shell injection' => '$env:SCHOOLTOOL_MAIN_SSH = "sftp_schooltool_at@example.test;whoami"',
    'unsafe path' => '$env:SCHOOLTOOL_MAIN_PATH = "/home/applications/../main/public_html"',
    'noncanonical path' => '$env:SCHOOLTOOL_MAIN_PATH = "/home//applications/preview/public_html"',
    'wrong root' => '$env:SCHOOLTOOL_MAIN_PATH = "/home/applications/preview"',
]);

it('accepts canonical Cloudways domain directories while rejecting traversal segments', function (): void {
    $process = deploymentSshProcess(<<<'POWERSHELL'
$env:SCHOOLTOOL_MAIN_PATH = '/home/example.cloudwaysapps.com/preview/public_html'
$env:SCHOOLTOOL_MAIN_UNIX_USER = 'mainapp'
$target = Get-SchooltoolDeploymentTarget 'MAIN'
if ($target.Path -ne $env:SCHOOLTOOL_MAIN_PATH) { throw 'Canonical path changed.' }
if ($target.LoginUser -ne 'sftp_schooltool_at' -or $target.User -ne 'mainapp') { throw 'Login and Unix identities were conflated.' }
if ((Get-SchooltoolRemoteGuard $target) -notmatch "= 'mainapp'") { throw 'Verified Unix owner not enforced.' }
function Get-SchooltoolSshExecutable { throw 'SCP_MUST_NOT_RUN' }
foreach ($path in @('/tmp/..', '/tmp/.', '/home/example.cloudwaysapps.com/../archive.stpreview', '/tmp//archive.stpreview')) {
    try { Copy-SchooltoolRemoteFile $target 'local' $path; throw 'UNSAFE_PATH_ACCEPTED' }
    catch { if ($_.Exception.Message -in @('SCP_MUST_NOT_RUN','UNSAFE_PATH_ACCEPTED')) { throw } }
}
Write-Output 'CANONICAL_PATH_CHECKED'
POWERSHELL);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('CANONICAL_PATH_CHECKED');
});

it('propagates SSH errors without treating them as deployment success', function (): void {
    $process = deploymentSshProcess(<<<'POWERSHELL'
function Get-Service { [pscustomobject]@{ Status = 'Running' } }
function Get-SchooltoolSshExecutable { 'Mock-Ssh' }
function Mock-Ssh { $global:LASTEXITCODE = 23 }
try { Invoke-SchooltoolRemote (Get-SchooltoolDeploymentTarget 'MAIN') 'true'; throw 'FAILED_SSH_ACCEPTED' }
catch { if ($_.Exception.Message -eq 'FAILED_SSH_ACCEPTED') { throw }; Write-Output $_.Exception.Message }
POWERSHELL);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('failed (exit 23)', 'no rollback is assumed');
});

it('forbids remote path injection before invoking a transfer process', function (): void {
    $process = deploymentSshProcess(<<<'POWERSHELL'
function Get-SchooltoolSshExecutable { throw 'SCP_MUST_NOT_RUN' }
try { Copy-SchooltoolRemoteFile (Get-SchooltoolDeploymentTarget 'MAIN') 'local' '/tmp/file;whoami'; throw 'UNSAFE_PATH_ACCEPTED' }
catch { if ($_.Exception.Message -in @('SCP_MUST_NOT_RUN','UNSAFE_PATH_ACCEPTED')) { throw }; Write-Output 'TRANSFER_REJECTED' }
POWERSHELL);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('TRANSFER_REJECTED');
});

function deploymentBinaryTransferFixture(): string
{
    return <<<'POWERSHELL'
$mock = Join-Path $env:SCHOOLTOOL_SSH_TEST_DIRECTORY 'fake ssh.php'
$child = @'
<?php
file_put_contents(getenv('SCHOOLTOOL_SSH_TEST_DIRECTORY').'/arguments.json', json_encode($argv));
$source = getenv('SCHOOLTOOL_SSH_TEST_DIRECTORY').'/bytes.bin';
$mode = getenv('SCHOOLTOOL_TRANSFER_TEST_MODE');
fwrite(STDERR, str_repeat('PRIVATE_DIAGNOSTIC', 16384));
if (in_array($mode, ['upload', 'failure-upload'], true)) {
    $output = fopen(getenv('SCHOOLTOOL_SSH_TEST_DIRECTORY').'/uploaded.bin', 'wb');
    stream_copy_to_stream(STDIN, $output);
    fclose($output);
} else {
    $input = fopen($source, 'rb');
    stream_copy_to_stream($input, STDOUT);
    fclose($input);
}
exit(in_array($mode, ['failure', 'failure-upload'], true) ? 23 : 0);
'@
[System.IO.File]::WriteAllText($mock, $child, (New-Object System.Text.UTF8Encoding($false)))
function Get-SchooltoolSshExecutable { param($Name); if ($Name -ne 'ssh') { throw 'SFTP_MUST_NOT_RUN' }; $env:SCHOOLTOOL_SSH_TEST_PHP }
$target = Get-SchooltoolDeploymentTarget 'MAIN'
$target.Options = @($mock) + @($target.Options)
$bytes = New-Object byte[] (2 * 1024 * 1024 + 31)
for ($i = 0; $i -lt $bytes.Length; $i++) { $bytes[$i] = $i % 256 }
$source = Join-Path $env:SCHOOLTOOL_SSH_TEST_DIRECTORY 'bytes.bin'
[System.IO.File]::WriteAllBytes($source, $bytes)
$expected = Get-SchooltoolFileChecksum $source
POWERSHELL;
}

it('streams binary uploads and downloads through native SSH without text conversion or diagnostic leakage', function (string $shell): void {
    $process = deploymentSshProcess(deploymentBinaryTransferFixture()."\n".<<<'POWERSHELL'
$env:SCHOOLTOOL_TRANSFER_TEST_MODE = 'upload'
if (@(Copy-SchooltoolRemoteFile $target $source '/tmp/private-transfer/release.tar.gz').Count -ne 0) { throw 'UPLOAD_POLLUTED_PIPELINE' }
if ((Get-SchooltoolFileChecksum (Join-Path $env:SCHOOLTOOL_SSH_TEST_DIRECTORY 'uploaded.bin')) -ne $expected) { throw 'UPLOAD_BYTES_CHANGED' }
$arguments = Get-Content -LiteralPath (Join-Path $env:SCHOOLTOOL_SSH_TEST_DIRECTORY 'arguments.json') -Raw -Encoding UTF8 | ConvertFrom-Json
foreach ($required in @('BatchMode=yes', 'StrictHostKeyChecking=yes', 'ForwardAgent=no', '-T', '--', 'sftp_schooltool_at@example.test')) {
    if ($arguments -notcontains $required) { throw "Missing transfer option $required" }
}
$command = $arguments[-1]
if (-not $command.Contains((Get-SchooltoolRemoteGuard $target)) -or -not $command.Contains("'$expected'")) { throw 'TRANSFER_GUARD_MISSING' }
if ($command -notmatch 'base64_decode\("([A-Za-z0-9+/=]+)"\)') { throw 'REMOTE_PROGRAM_QUOTING_CHANGED' }
$remoteProgram = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($Matches[1]))
foreach ($required in @("'x+b'", 'realpath($parent)', 'posix_geteuid()', 'hash_equals', 'stream_copy_to_stream')) {
    if (-not $remoteProgram.Contains($required)) { throw "Remote safeguard missing: $required" }
}
$env:SCHOOLTOOL_TRANSFER_TEST_MODE = 'download'
$destination = Join-Path $env:SCHOOLTOOL_SSH_TEST_DIRECTORY 'download with spaces.bin'
if (@(Copy-SchooltoolRemoteFile $target $destination '/private/archive.stpreview' -Download).Count -ne 0) { throw 'DOWNLOAD_POLLUTED_PIPELINE' }
if ((Get-SchooltoolFileChecksum $destination) -ne $expected) { throw 'DOWNLOAD_BYTES_CHANGED' }
if (@(Get-ChildItem -LiteralPath $env:SCHOOLTOOL_SSH_TEST_DIRECTORY -Filter '*.partial').Count -ne 0) { throw 'TEMPORARY_FILE_RETAINED' }
Write-Output 'BINARY_TRANSFER_VERIFIED'
POWERSHELL, $shell);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('BINARY_TRANSFER_VERIFIED')->not->toContain('PRIVATE_DIAGNOSTIC')
        ->and($process->getErrorOutput())->not->toContain('PRIVATE_DIAGNOSTIC');
})->with(['powershell', 'pwsh']);

it('rejects failed binary transfers and preserves existing local files', function (string $shell): void {
    $process = deploymentSshProcess(deploymentBinaryTransferFixture()."\n".<<<'POWERSHELL'
$env:SCHOOLTOOL_TRANSFER_TEST_MODE = 'failure'
$destination = Join-Path $env:SCHOOLTOOL_SSH_TEST_DIRECTORY 'failed-download.bin'
try { Copy-SchooltoolRemoteFile $target $destination '/private/archive.stpreview' -Download; throw 'FAILED_TRANSFER_ACCEPTED' }
catch { if ($_.Exception.Message -notmatch 'exit 23') { throw } }
if (Test-Path -LiteralPath $destination) { throw 'FAILED_DOWNLOAD_PUBLISHED' }
if (@(Get-ChildItem -LiteralPath $env:SCHOOLTOOL_SSH_TEST_DIRECTORY -Filter '*.partial').Count -ne 0) { throw 'FAILED_DOWNLOAD_RETAINED' }
$env:SCHOOLTOOL_TRANSFER_TEST_MODE = 'failure-upload'
try { Copy-SchooltoolRemoteFile $target $source '/private/archive.stpreview'; throw 'FAILED_UPLOAD_ACCEPTED' }
catch { if ($_.Exception.Message -notmatch 'exit 23') { throw } }
$env:SCHOOLTOOL_TRANSFER_TEST_MODE = 'download'
try { Copy-SchooltoolRemoteFile $target $source '/private/archive.stpreview' -Download; throw 'EXISTING_FILE_OVERWRITTEN' }
catch { if ($_.Exception.Message -notmatch 'already exists') { throw } }
if ((Get-SchooltoolFileChecksum $source) -ne $expected) { throw 'EXISTING_FILE_CHANGED' }
Write-Output 'TRANSFER_FAILURE_HANDLED'
POWERSHELL, $shell);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('TRANSFER_FAILURE_HANDLED')->not->toContain('PRIVATE_DIAGNOSTIC');
})->with(['powershell', 'pwsh']);

it('refuses malformed remote JSON instead of assuming a snapshot is ready', function (): void {
    $process = deploymentSshProcess(<<<'POWERSHELL'
function Invoke-SchooltoolRemote { 'not-json' }
try { Invoke-SchooltoolRemoteJson (Get-SchooltoolDeploymentTarget 'MAIN') 'true'; throw 'BAD_METADATA_ACCEPTED' }
catch { if ($_.Exception.Message -eq 'BAD_METADATA_ACCEPTED') { throw }; Write-Output $_.Exception.Message }
POWERSHELL);
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('did not return valid deployment metadata');
});

it('rejects invalid release proof responses without treating saved releases as approved', function (string $mutation): void {
    $command = <<<'POWERSHELL'
$script:proofResponse = @{commit=('a'*40);run_id=123;run_attempt=1;lane='full';url='https://github.com/ITStudioAT/schooltool/actions/runs/123'}
$script:proofExit = 0
$script:malformed = $false
function php {
    $global:LASTEXITCODE = $script:proofExit
    if ($script:malformed) { 'not-json' } else { $script:proofResponse | ConvertTo-Json -Compress }
}
POWERSHELL;
    $command .= "\n".$mutation."\n".<<<'POWERSHELL'
try { Assert-SchooltoolCiRelease -Commit ('a'*40); throw 'INVALID_PROOF_ACCEPTED' }
catch { if ($_.Exception.Message -ceq 'INVALID_PROOF_ACCEPTED') { throw }; Write-Output 'INVALID_PROOF_BLOCKED' }
POWERSHELL;
    $process = deploymentSshProcess($command);
    expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput())
        ->and($process->getOutput())->toContain('INVALID_PROOF_BLOCKED');
})->with([
    'failed proof command' => '$script:proofExit = 1',
    'invalid JSON' => '$script:malformed = $true',
    'stale commit' => '$script:proofResponse.commit = ("b"*40)',
    'missing run' => '$script:proofResponse.Remove("run_id")',
    'missing attempt' => '$script:proofResponse.Remove("run_attempt")',
    'unknown lane' => '$script:proofResponse.lane = "skipped"',
    'foreign repository URL' => '$script:proofResponse.url = "https://github.com/other/repository/actions/runs/123"',
    'shell syntax in run ID' => '$script:proofResponse.run_id = "123;echo"',
]);

it('deploys only an unchanged, smoke checked release with successful exact CI', function (string $scenario, bool $allowed, string $shell): void {
    $command = '$script:scenario = '.var_export($scenario, true)."\n".<<<'POWERSHELL'
$script:remoteUpdates = 0
$script:auditPassed = $false
$script:smokePassed = $false
function Assert-SchooltoolRepository {}
function Assert-SchooltoolClean {}
function Update-SchooltoolRemote { $script:remoteUpdates++ }
function Invoke-SchooltoolGit {
    $arguments = $args -join ' '
    if ($arguments -like '*:deployment/*') {
        if ($args[0] -cne '--no-replace-objects') { throw 'Release metadata may be substituted through Git replace refs.' }
        $arguments = $args[1..($args.Count-1)] -join ' '
    }
    switch ($arguments) {
        'branch --show-current' { 'main'; return }
        'rev-parse HEAD' { if ($script:remoteUpdates -gt 1 -and $script:scenario -eq 'checkout changed') { 'e'*40 } else { 'a'*40 }; return }
        'rev-parse refs/remotes/origin/main' { if ($script:remoteUpdates -gt 1 -and $script:scenario -eq 'main changed') { 'f'*40 } else { 'a'*40 }; return }
        'ls-remote --refs origin refs/heads/main' { ('a'*40) + [char]9 + 'refs/heads/main'; return }
    }
    if ($arguments -like 'show *:deployment/source-commit') { 'b'*40; return }
    if ($arguments -like 'show *:deployment/frontend-build.sha256') { 'c'*64; return }
    if ($arguments -like 'rev-parse *:deployment/source-manifest.sha256') { 'd'*40; return }
    if ($arguments -ceq ('--no-replace-objects -c gpg.minTrustLevel=fully verify-commit ' + ('a'*40))) {
        if ($script:scenario -eq 'bad signature') { throw 'Signature rejected.' }
        return
    }
    throw "Unexpected Git fixture: $arguments"
}
function Assert-SchooltoolReleasePackage {
    param([string]$Commit, [string]$SourceCommit)
    if ($Commit -cne ('a'*40) -or $SourceCommit -cne ('b'*40)) { throw 'Unpinned package.' }
    if ($script:scenario -eq 'bad package') { throw 'Package rejected.' }
}
function Assert-SchooltoolReleaseDependencyAudit {
    param([string]$Commit)
    if ($Commit -cne ('a'*40) -or $script:remoteUpdates -ne 1) { throw 'Unpinned or late dependency audit.' }
    if ($script:scenario -eq 'audit failed') { throw 'Dependency audit rejected the release.' }
    $script:auditPassed = $true
}
function Invoke-SchooltoolReleaseSmoke {
    param([string]$Commit)
    if ($Commit -cne ('a'*40) -or $script:remoteUpdates -ne 1 -or -not $script:auditPassed) { throw 'Unpinned or late smoke.' }
    if ($script:scenario -eq 'smoke failed') { throw 'Smoke failed.' }
    $script:smokePassed = $true
}
function Wait-SchooltoolCiRelease {
    param([string]$Commit)
    if ($Commit -cne ('a'*40)) { throw 'Unpinned CI check.' }
    if ($script:scenario -eq 'ci failed') { throw 'CI rejected the release.' }
    $script:ciPassed = $true
}
function Read-Host { Write-Output 'UNEXPECTED_DEPLOY_PROMPT'; throw 'Deployment must be non-interactive.' }
function Invoke-SchooltoolRemote { Write-Output 'READ_ONLY_PREFLIGHT' }
function Send-SchooltoolLiveRelease {
    param($Target, $Commit, $SourceCommit, $ArchiveHash, $ManifestBlob)
    if ($script:remoteUpdates -ne 2 -or -not $script:smokePassed -or -not $script:ciPassed -or $Commit -cne ('a'*40) -or $SourceCommit -cne ('b'*40) -or $ArchiveHash -cne ('c'*64) -or $ManifestBlob -cne ('d'*40)) { throw 'Deployment lost its pinned identity.' }
    Write-Output 'PINNED_LIVE_DEPLOYMENT'
}
try { gitdeploy }
catch { Write-Output ('DEPLOYMENT_BLOCKED: ' + $_.Exception.Message) }
POWERSHELL;
    $process = deploymentSshProcess($command, $shell);
    expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput())
        ->and($process->getOutput())->not->toContain('UNEXPECTED_DEPLOY_PROMPT');
    if ($allowed) {
        expect($process->getOutput())->toContain('PINNED_LIVE_DEPLOYMENT')->not->toContain('DEPLOYMENT_BLOCKED');
    } else {
        expect($process->getOutput())->toContain('DEPLOYMENT_BLOCKED')->not->toContain('PINNED_LIVE_DEPLOYMENT');
    }
    if (in_array($scenario, ['bad signature', 'bad package', 'audit failed', 'smoke failed'], true)) {
        expect($process->getOutput())->not->toContain('READ_ONLY_PREFLIGHT');
    }
})->with([
    'successful CI permits deployment' => ['ci passed', true],
    'failed CI prevents deployment' => ['ci failed', false],
    'signature validation failed' => ['bad signature', false],
    'package failed' => ['bad package', false],
    'dependency audit failed' => ['audit failed', false],
    'smoke failed' => ['smoke failed', false],
    'remote main advanced' => ['main changed', false],
    'local checkout changed' => ['checkout changed', false],
])->with(['powershell', 'pwsh']);
it('rejects backend changes hidden among release artifacts including renamed source files', function (bool $changed): void {
    $code = '$script:changed = '.($changed ? '$true' : '$false')."\n".<<<'POWERSHELL'
function php {
    $global:LASTEXITCODE = 0
    @{equivalent=$true;base=('a'*40);head=('a'*40)} | ConvertTo-Json -Compress
}
function Invoke-SchooltoolGit {
    if (($args[0..3] -join ' ') -cne '--no-replace-objects diff --no-renames --name-only') { throw 'Source rename detection is unsafe.' }
    'deployment/source-manifest.sha256'
    if ($script:changed) { 'app/Source.php' }
}
try {
    Assert-SchooltoolReleasePackage -Commit ('a'*40) -SourceCommit ('b'*40)
    if ($script:changed) { throw 'SOURCE_CHANGE_ACCEPTED' }
    Write-Output 'PACKAGE_ACCEPTED'
}
catch {
    if (-not $script:changed -or $_.Exception.Message -cne 'The release commit contains changes beyond its bound artifacts.') { throw }
    Write-Output 'SOURCE_CHANGE_BLOCKED'
}
POWERSHELL;
    $process = deploymentSshProcess($code);
    expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput())
        ->and($process->getOutput())->toContain($changed ? 'SOURCE_CHANGE_BLOCKED' : 'PACKAGE_ACCEPTED');
})->with([false, true]);

it('transfers the pinned live launcher and preserves failures while cleaning up', function (bool $fail, string $shell): void {
    $code = '$script:fail = '.($fail ? '$true' : '$false')."\n".<<<'POWERSHELL'
function Invoke-SchooltoolGit {
    if (($args -join ' ') -cne ('--no-replace-objects show ' + ('a'*40) + ':scripts/pdeploy_cloudways.sh')) { throw 'Wrong launcher source.' }
    '#!/bin/bash'
    '# background-ci-v1 SCHOOLTOOL_DEPLOY_PROJECT_DIRECTORY'
}
function Copy-SchooltoolRemoteFile {
    param($Target,$LocalPath,$RemotePath)
    $script:localPath = $LocalPath
    $script:remotePath = $RemotePath
    if ([IO.File]::ReadAllText($LocalPath).Contains("`r")) { throw 'Launcher line endings changed.' }
    if (-not $RemotePath.StartsWith($Target.Path + '/storage/framework/schooltool-pdeploy-')) { throw 'Unsafe staging path.' }
    if (-not $script:privateDirectory -or $RemotePath -cne ($script:privateDirectory + '/launcher.sh')) { throw 'Private transfer directory missing.' }
    Write-Output 'PINNED_LAUNCHER_UPLOADED'
}
function Invoke-SchooltoolRemote {
    param($Target,$Command)
    if ($Command -match "^umask 077; mkdir -m 700 -- '([^']+)'$") { $script:privateDirectory = $Matches[1]; Write-Output 'PRIVATE_DIRECTORY_CREATED'; return }
    if ($Command.StartsWith('rm -f -- ')) { Write-Output 'REMOTE_LAUNCHER_REMOVED'; return }
    if ($Command -ceq "rmdir -- '$script:privateDirectory'") { Write-Output 'PRIVATE_DIRECTORY_REMOVED'; return }
    foreach ($pin in @('SCHOOLTOOL_EXPECTED_MAIN_COMMIT','SCHOOLTOOL_EXPECTED_SOURCE_COMMIT','SCHOOLTOOL_EXPECTED_FRONTEND_SHA256','SCHOOLTOOL_EXPECTED_SOURCE_MANIFEST_BLOB',"SCHOOLTOOL_PUBLICATION_POLICY='background-ci-v1'",'sha256sum -c -')) {
        if (-not $Command.Contains($pin)) { throw 'Missing pinned handoff.' }
    }
    if ($Command.Contains('SCHOOLTOOL_CI_RUN')) { throw 'Invented CI evidence.' }
    if ($script:fail) { throw 'SIMULATED_DEPLOYMENT_FAILURE' }
    Write-Output 'STAGED_LAUNCHER_EXECUTED'
}
try { Send-SchooltoolLiveRelease (Get-SchooltoolDeploymentTarget 'MAIN') ('a'*40) ('b'*40) ('c'*64) ('d'*40) }
catch { if (-not $script:fail -or $_.Exception.Message -cne 'SIMULATED_DEPLOYMENT_FAILURE') { throw }; Write-Output 'FAILURE_PRESERVED' }
if (Test-Path -LiteralPath $script:localPath) { throw 'Local launcher not removed.' }
POWERSHELL;
    $process = deploymentSshProcess($code, $shell);
    expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput())
        ->and($process->getOutput())->toContain('PRIVATE_DIRECTORY_CREATED', 'PINNED_LAUNCHER_UPLOADED', 'REMOTE_LAUNCHER_REMOVED', 'PRIVATE_DIRECTORY_REMOVED', $fail ? 'FAILURE_PRESERVED' : 'STAGED_LAUNCHER_EXECUTED');
})->with([false, true])->with(['powershell', 'pwsh']);

it('waits for CI safely with progress in native PowerShell', function (string $scenario, string $expected, string $shell): void {
    $command = '$script:scenario = '.var_export($scenario, true)."\n".<<<'POWERSHELL'
$script:polls = 0
$script:sleeps = 0
$script:proofCalls = 0
function Invoke-SchooltoolGit {
    if (($args -join ' ') -cne 'ls-remote --refs origin refs/heads/main') { throw 'Unexpected Git request.' }
    $changed = ($script:scenario -eq 'main changed' -and $script:polls -gt 0) -or
        ($script:scenario -eq 'main changed after proof' -and $script:proofCalls -gt 0)
    if ($changed) { ('b'*40) + "`trefs/heads/main" } else { ('a'*40) + "`trefs/heads/main" }
}
function Get-SchooltoolCiStatus {
    param([string]$Commit)
    if ($Commit -cne ('a'*40)) { throw 'Unpinned status request.' }
    $script:polls++
    if ($script:scenario -eq 'untrusted') { throw 'Untrusted workflow identity.' }
    $states = @('missing', 'queued', 'in_progress', 'completed')
    $state = $states[[Math]::Min($script:polls - 1, 3)]
    $conclusion = if ($state -eq 'completed') { 'success' } else { $null }
    if ($script:scenario -eq 'missing') { $state = 'missing' }
    if ($script:scenario -in @('timeout', 'cancel')) { $state = 'in_progress' }
    if ($script:scenario -in @('failure', 'cancelled', 'action_required')) { $state = 'completed'; $conclusion = $script:scenario }
    if ($script:scenario -in @('main changed after proof', 'invalid proof')) { $state = 'completed'; $conclusion = 'success' }
    $jobState = if ($state -eq 'completed') { 'completed' } else { 'in_progress' }
    $jobConclusion = $conclusion
    if ($script:scenario -eq 'failed job') { $state = 'in_progress'; $jobState = 'completed'; $jobConclusion = 'failure' }
    [pscustomobject]@{commit=$Commit;status=$state;conclusion=$conclusion;run_id=123;run_attempt=1;
        jobs=@([pscustomobject]@{name='PHP sequential coverage';status=$jobState;conclusion=$jobConclusion});
        url='https://github.com/ITStudioAT/schooltool/actions/runs/123'}
}
function Assert-SchooltoolCiRelease {
    param([string]$Commit)
    if ($Commit -cne ('a'*40)) { throw 'Unpinned proof request.' }
    $script:proofCalls++
    if ($script:scenario -eq 'invalid proof') { throw 'Required release job is not valid.' }
    [pscustomobject]@{commit=$Commit;run_id=123;run_attempt=1;lane='full';url='https://github.com/ITStudioAT/schooltool/actions/runs/123'}
}
function Start-Sleep {
    param([int]$Seconds)
    $script:sleeps++
    if ($script:scenario -eq 'cancel') { throw [System.OperationCanceledException]::new('Operator cancelled wait.') }
    if ($script:scenario -in @('timeout', 'missing')) { Microsoft.PowerShell.Utility\Start-Sleep -Seconds $Seconds }
    if ($script:sleeps -gt 4) { throw 'Unbounded polling.' }
}
try {
    $timeout = if ($script:scenario -eq 'timeout') { 1 } else { 10 }
    $proof = Wait-SchooltoolCiRelease -Commit ('a'*40) -TimeoutSeconds $timeout -DiscoverySeconds 1 -PollSeconds 1
    if ($script:scenario -cne 'success' -or $proof.lane -cne 'full' -or $script:proofCalls -ne 1 -or $script:polls -ne 4) { throw 'Unsafe approval.' }
    Write-Output 'CI_READY'
}
catch {
    if ($_.Exception.Message -ceq 'Unsafe approval.') { throw }
    Write-Output "CI_STOPPED: $($_.Exception.Message)"
}
if ($script:scenario -in @('failure', 'cancelled', 'action_required', 'failed job', 'untrusted') -and $script:sleeps -ne 0) { throw 'Waited on terminal failure.' }
if ($script:scenario -notin @('success', 'invalid proof', 'main changed after proof') -and $script:proofCalls -ne 0) { throw 'Tried to approve incomplete checks.' }
POWERSHELL;
    $process = deploymentSshProcess($command, $shell);
    expect($process->isSuccessful())->toBeTrue($process->getOutput().$process->getErrorOutput())
        ->and($process->getOutput())->toContain($expected, 'Ctrl+C');
    if ($scenario === 'success') {
        expect($process->getOutput())->toContain('queued', 'in_progress', 'PHP sequential coverage', 'https://github.com/ITStudioAT/schooltool/actions/runs/123');
    } else {
        expect($process->getOutput())->toContain('CI_STOPPED')->not->toContain('CI_READY');
    }
})->with([
    ['success', 'CI_READY'], ['failure', 'GitHub checks failed'], ['cancelled', 'GitHub checks failed'],
    ['action_required', 'GitHub checks failed'], ['failed job', 'PHP sequential coverage: failure'],
    ['untrusted', 'Untrusted workflow identity'], ['missing', 'No exact release check'],
    ['timeout', 'Stopped waiting after'], ['cancel', 'Operator cancelled wait'],
    ['main changed', 'main changed while waiting'], ['main changed after proof', 'main changed while waiting'],
    ['invalid proof', 'required trusted release proof is invalid'],
])->with(['powershell', 'pwsh']);

it('does not continue to confirmation after a PowerShell pipeline stop', function (string $shell): void {
    $process = deploymentSshProcess(<<<'POWERSHELL'
function Invoke-SchooltoolGit { ('a'*40) + "`trefs/heads/main" }
function Get-SchooltoolCiStatus {
    [pscustomobject]@{status='in_progress';run_id=123;run_attempt=1;jobs=@();url='https://github.com/ITStudioAT/schooltool/actions/runs/123'}
}
function Assert-SchooltoolCiRelease { Write-Host 'UNSAFE_PROOF'; throw 'Unexpected proof call.' }
function Start-Sleep { throw [System.Management.Automation.PipelineStoppedException]::new() }
Wait-SchooltoolCiRelease -Commit ('a'*40)
Write-Host 'UNSAFE_CONFIRMATION'
POWERSHELL, $shell);
    expect($process->getOutput())->toContain('Ctrl+C', 'in_progress')
        ->not->toContain('UNSAFE_PROOF', 'UNSAFE_CONFIRMATION');
})->with(['powershell', 'pwsh']);
