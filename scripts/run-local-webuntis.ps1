param(
    [Parameter(Mandatory)][string]$OutputFile,
    [switch]$Check
)

function Save-WebUntisArchive([string]$CsvPath, [string]$ArchiveName, [string]$DropboxHelpers) {
    . (Join-Path $DropboxHelpers 'vault.ps1')
    . (Join-Path $DropboxHelpers 'oauth.ps1')

    $target = "/AI PLAYWRIGHT/Webuntis/Fehlzeiten/Webuntis-csv-Berichte/$ArchiveName"
    $bytes = [IO.File]::ReadAllBytes($CsvPath)
    $passphrase = ConvertFrom-DropboxOnlineSecureString (Get-Content -LiteralPath (Get-DropboxOnlineLocalPassphrasePath) -Raw | ConvertTo-SecureString)
    $token = Get-DropboxOnlineAccessToken (Get-DropboxOnlineVaultPath) $passphrase
    $passphrase = $null
    $handler = [Net.Http.HttpClientHandler]::new()
    $handler.AllowAutoRedirect = $false
    $client = [Net.Http.HttpClient]::new($handler)
    $client.Timeout = [TimeSpan]::FromSeconds(12)

    try {
        $client.DefaultRequestHeaders.Authorization = [Net.Http.Headers.AuthenticationHeaderValue]::new('Bearer', $token)
        $token = $null
        $upload = [Net.Http.HttpRequestMessage]::new('POST', 'https://content.dropboxapi.com/2/files/upload')
        try {
            $upload.Headers.Add('Dropbox-API-Arg', (@{
                path = $target; mode = 'add'; autorename = $false; mute = $true; strict_conflict = $true
            } | ConvertTo-Json -Compress))
            $upload.Content = [Net.Http.ByteArrayContent]::new($bytes)
            $upload.Content.Headers.ContentType = [Net.Http.Headers.MediaTypeHeaderValue]::new('application/octet-stream')
            $response = $client.SendAsync($upload).GetAwaiter().GetResult()
            try {
                if (-not $response.IsSuccessStatusCode) { throw "archive-upload-http-$([int]$response.StatusCode)" }
                $saved = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult() | ConvertFrom-Json
                if ($saved.path_display -ine $target -or $saved.size -ne $bytes.Length -or -not $saved.rev) {
                    throw 'archive-upload-metadata-mismatch'
                }
            } finally { $response.Dispose() }
        } finally { $upload.Dispose() }

        $verify = [Net.Http.HttpRequestMessage]::new('POST', 'https://content.dropboxapi.com/2/files/download')
        try {
            $verify.Headers.Add('Dropbox-API-Arg', (@{ path = $target } | ConvertTo-Json -Compress))
            $response = $client.SendAsync($verify).GetAwaiter().GetResult()
            try {
                if (-not $response.IsSuccessStatusCode) { throw "archive-verify-http-$([int]$response.StatusCode)" }
                $metadata = $response.Headers.GetValues('Dropbox-API-Result') | Select-Object -First 1 | ConvertFrom-Json
                $downloaded = $response.Content.ReadAsByteArrayAsync().GetAwaiter().GetResult()
                $originalHash = [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData($bytes))
                $downloadedHash = [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData($downloaded))
                if ($metadata.rev -ne $saved.rev -or $downloadedHash -ne $originalHash) {
                    throw 'archive-verify-content-mismatch'
                }
            } finally { $response.Dispose() }
        } finally { $verify.Dispose() }
    } finally { $client.Dispose() }
}

$ErrorActionPreference = 'Stop'
$installation = Join-Path $env:LOCALAPPDATA 'Schooltool\WebUntis'
$statusFile = Join-Path $installation 'last-status.txt'
$stage = 'initializing'
[IO.File]::WriteAllText($statusFile, $stage)
$settings = Get-Content -LiteralPath (Join-Path $installation 'installation.json') -Raw | ConvertFrom-Json
$temporaryRoot = (Get-Item -LiteralPath $settings.temporaryRoot).FullName
$skills = Join-Path $env:USERPROFILE '.agents\skills'
$dropbox = Join-Path $skills 'dropbox-online-2027\scripts\dropbox-online.ps1'
$loadAccess = Join-Path $skills 'webuntis-zugang\scripts\load-online.ps1'
$runner = Join-Path $installation 'webuntis-bericht-schooltool.cjs'
$node = (Get-Command node.exe -CommandType Application -TotalCount 1).Source

$output = [IO.Path]::GetFullPath($OutputFile)
$outputParent = Get-Item -LiteralPath ([IO.Path]::GetDirectoryName($output))
if ($outputParent.Parent.FullName -ne $installation -or $outputParent.Name -notmatch '^run-[a-f0-9-]{36}$' -or
    $outputParent.Attributes.HasFlag([IO.FileAttributes]::ReparsePoint) -or
    [IO.Path]::GetFileName($output) -ne 'report.csv' -or (Test-Path -LiteralPath $output)) {
    throw 'Invalid private export destination.'
}

$work = Join-Path $temporaryRoot ("schooltool-webuntis-" + [Guid]::NewGuid().ToString('N'))
$skill = $null
$access = $null
try {
    New-Item -ItemType Directory -Path $work | Out-Null
    $userSid = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
    & icacls.exe $work /inheritance:r /grant:r "*$($userSid):(OI)(CI)F" '*S-1-5-18:(OI)(CI)F' | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'Private work directory could not be secured.' }

    $assignmentFile = Join-Path $work 'Schuljahre.json'
    $stage = 'mapping'
    & $dropbox -Action download `
        -Path '/AI 2027/10_Arbeitsbereiche/Schule/Skills/WebUntis/Fehlzeiten/Schuljahre.json' `
        -Destination $assignmentFile | Out-Null
    $assignment = Get-Content -LiteralPath $assignmentFile -Raw -Encoding UTF8 | ConvertFrom-Json -AsHashtable
    $year = $assignment.aktuelles_schuljahr
    if ($year -notmatch '^\d{4}[-/]\d{2,4}$') { throw 'Current school year is not configured.' }

    $scope = $assignment.kontexte[$year]
    if (-not $scope -or $scope.schluessel -notin @('cdgym', 'gfb-salzburg') -or
        $scope.schluessel -ne $settings.school -or $scope.klasse -notmatch '^[\p{L}\p{N}-]{1,24}$' -or
        -not $assignment.zuordnungen[$year] -or
        -not (Test-Path -LiteralPath $assignment.zuordnungen[$year] -PathType Container)) {
        throw 'School year, class, or result directory is not configured.'
    }

    $stage = 'access'
    $skill = ((& $loadAccess -TemporaryRoot $temporaryRoot) -join "`n") | ConvertFrom-Json
    if ($skill.marker -ne 'SKILL_SOURCE_RECEIPT') { throw 'Missing access-skill receipt.' }
    $access = ((& $skill.prepare -TemporaryRoot $temporaryRoot -School $scope.schluessel) -join "`n") | ConvertFrom-Json
    if ($access.marker -ne 'WEBUNTIS_SOURCE_RECEIPT') { throw 'Missing WebUntis access receipt.' }

    $arguments = @(
        $runner, $scope.klasse, $scope.schluessel, $output, $temporaryRoot,
        (Join-Path $access.helpers 'withWebUntisCredentials.mjs'),
        (Join-Path $access.vaults "$($scope.schluessel).vault.json")
    )
    if ($Check) { $arguments += '--check' }
    $stage = 'export'
    $runnerOutput = (& $node @arguments 2>&1) -join "`n"
    if ($LASTEXITCODE -ne 0) {
        $marker = [regex]::Match($runnerOutput, 'WEBUNTIS_EXPORT_FAILED step=(?:[0-9]+|unknown) status=(?:[0-9]{3}|none) credentials=(?:true|false)').Value
        if ($marker) { $stage = $marker }
        throw 'WebUntis runner did not complete.'
    }
    if ($Check) {
        $stage = 'completed'
        'WebUntis-Anmeldeformular erfolgreich geprüft.'
        return
    }

    $csv = Get-Item -LiteralPath $output
    if ($csv.PSIsContainer -or $csv.Attributes.HasFlag([IO.FileAttributes]::ReparsePoint) -or
        $csv.Length -lt 1 -or $csv.Length -gt 10MB) {
        throw 'Invalid WebUntis export file.'
    }

    $now = [TimeZoneInfo]::ConvertTimeBySystemTimeZoneId([DateTimeOffset]::UtcNow, 'W. Europe Standard Time')
    $archiveName = 'webuntis-fehlzeiten_{0:yyyy-MM-dd_HH-mm-ss}_{1}.csv' -f $now, $outputParent.Name.Substring(4,8)
    $stage = 'archive'
    try {
        Save-WebUntisArchive -CsvPath $output -ArchiveName $archiveName -DropboxHelpers (Split-Path $dropbox -Parent)
        $stage = "completed archive=$archiveName"
    } catch {
        $reason = $_.Exception.Message
        $stage = if ($reason -match '^archive-(?:upload|verify)-(?:http-\d{3}|metadata-mismatch|content-mismatch)$') { $reason } else { 'archive-unconfirmed' }
        exit 20
    }
} finally {
    [IO.File]::WriteAllText($statusFile, $stage)
    foreach ($owned in @($work, $skill.work, $access.work)) {
        if ($owned -and (Test-Path -LiteralPath $owned -PathType Container)) {
            $item = Get-Item -LiteralPath $owned
            if ($item.Parent.FullName -eq $temporaryRoot -and
                $item.Name -match '^(schooltool-webuntis|webuntis-skill|webuntis-access)-[a-f0-9]{32}$' -and
                -not $item.Attributes.HasFlag([IO.FileAttributes]::ReparsePoint)) {
                Remove-Item -LiteralPath $item.FullName -Recurse -Force
            }
        }
    }
}
