param([Parameter(Mandatory = $true)][string]$Request)
$ErrorActionPreference = 'Stop'
if ([Environment]::OSVersion.Platform -ne [PlatformID]::Win32NT -or $Request -cnotmatch '^[A-Za-z0-9+/]+={0,2}$') {
    throw 'Register live reads require the local Windows workstation and an encoded request.'
}
$stage = 'configuration'
try {
    . (Join-Path $PSScriptRoot 'git_ssh_helpers.ps1')
    $target = Get-SchooltoolDeploymentTarget -Site MAIN
    # The export travels in the guarded command; SSH never needs the HTTP request's stdin.
    $stage = 'program'
    $program = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'register-live-export.php') -Encoding UTF8 -Raw
    if (-not $program.Contains('__REGISTER_REQUEST__')) {
        throw 'The register export placeholder is missing.'
    }
    $program = $program.Replace('__REGISTER_REQUEST__', $Request)
    $encoded = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($program))
    $stage = 'ssh'
    Invoke-SchooltoolRemote -Target $target -AsciiInput $encoded -Command 'base64 --decode | php -d memory_limit=512M -d display_errors=0 -d log_errors=0'
}
catch {
    [Console]::Error.WriteLine("Register local read failed at $stage.")
    exit 1
}
