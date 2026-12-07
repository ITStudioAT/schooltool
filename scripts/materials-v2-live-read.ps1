param([Parameter(Mandatory = $true)][string]$Request)
$ErrorActionPreference = 'Stop'
if ([Environment]::OSVersion.Platform -ne [PlatformID]::Win32NT -or $Request -cnotmatch '^[A-Za-z0-9+/]+={0,2}$') {
    throw 'Materials live reads require the local Windows workstation and an encoded request.'
}

. (Join-Path $PSScriptRoot 'git_ssh_helpers.ps1')
$target = Get-SchooltoolDeploymentTarget -Site MAIN
$target.Options = @($target.Options) + @('-n')
$program = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'materials-v2-live-export.php') -Encoding UTF8 -Raw
$encoded = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($program.Replace('__MATERIALS_REQUEST__', $Request)))
Invoke-SchooltoolRemote -Target $target -Command ('printf %s ''' + $encoded + ''' | base64 --decode | php -d display_errors=0 -d log_errors=0 -d memory_limit=512M')
