param(
    [Parameter(Mandatory)][string]$ReviewedReportScript,
    [Parameter(Mandatory)][string]$TemporaryRoot,
    [Parameter(Mandatory)][ValidateSet('cdgym', 'gfb-salzburg')][string]$School
)

$ErrorActionPreference = 'Stop'
$directory = Join-Path $env:LOCALAPPDATA 'Schooltool\WebUntis'
$directoryItem = New-Item -ItemType Directory -Path $directory -Force
if ($directoryItem.Attributes.HasFlag([IO.FileAttributes]::ReparsePoint)) {
    throw 'The installation directory must not be a junction or symlink.'
}
$userSid = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
& icacls.exe $directory /inheritance:r /grant:r "*$($userSid):(OI)(CI)F" '*S-1-5-18:(OI)(CI)F' | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'Private installation directory could not be secured.' }

# Pin the reviewed webuntis-bericht.cjs revision; never execute arbitrary code from Dropbox.
if ((Get-FileHash -LiteralPath $ReviewedReportScript).Hash -ne '218A6B17EB7ABADFC0D1DFCD75C9E57780CE7A62209B669F35D08D456DF2944F') {
    throw 'Unexpected report script revision.'
}

$source = [IO.File]::ReadAllText($ReviewedReportScript) -replace "`r`n", "`n"
$source = $source.Replace("const { execFileSync } = require('node:child_process');", "const { pathToFileURL } = require('node:url');")
$source = $source.Replace("const { stat, writeFile } = require('node:fs/promises');", "const { writeFile } = require('node:fs/promises');")
$source = $source -replace '(?m)^const (bitwardenServer|bitwardenCli|reportFolder|\{ randomUUID \}|\{ join \}) = [^\n]*\n', ''
$source = $source -replace '(?s)function runBitwarden\(.*?(?=function isWebUntisUrl)', ''
$source = $source -replace '(?s)function readWebUntisLogin\(.*?(?=function isAbsenceCsv)', ''
$source = $source -replace '(?m)^const reportStatus = [^\n]+\n', ''
$source = $source -replace '(?s)function isAbsenceCsv\(.*?(?=function webUntisDate)', "const { downloadAbsenceReport } = require('./local-webuntis-download.cjs');`n`n"
$source = $source -replace '(?s)async function waitForReport\(.*?(?=function trackAttendanceUpdates)', ''
# Keep Playwright on its windowless Chromium Headless Shell instead of the installed Chrome browser.
$source = $source.Replace("    channel: 'chrome',`n", '')
$source = $source.Replace("await browser.newPage({ viewport:", "await browser.newPage({ acceptDownloads: false, viewport:")
$source = $source.Replace("    filterAbsences: 'filterAbsencesKlasse1',", "    filterAbsences: 'filterAbsencesKlasse1',`n    withMinorStudentsOnly: 'withMinorStudentsOnly1',")
$source = $source.Replace('async function exportOpenAbsences(page, folder, requestedClass)', 'async function exportOpenAbsences(page, outputFile, requestedClass)')
$source = $source -replace '(?s)  console\.log\(`WebUntis-Filter.*?(?=async function openWebUntis)', @'
  const request = await reportRequestFromForm(attendance, selectedClass);
  const csv = await downloadAbsenceReport(page.context(), request);
  await writeFile(outputFile, csv, { flag: 'wx' });
}

'@
$source = $source -replace '(?s)  const \[classArg, .*?(?=  const \{ chromium \})', @'
  const [requestedClass, school, outputFile, apiWorkRoot, helper, vaultPath, check, ...extra] = process.argv.slice(2);
  if (!/^[\p{L}\p{N}-]{1,24}$/u.test(requestedClass ?? '') || !school || !outputFile || !helper ||
      !vaultPath || (check && check !== '--check') || extra.length) throw new SetupError('Invalid export configuration.');
  const { withWebUntisCredentials, WEBUNTIS_SCHOOLS } = await import(pathToFileURL(helper).href);
  if (WEBUNTIS_SCHOOLS[school]?.origin !== webUntis.origin) throw new SetupError('Unexpected school origin.');
  const checkOnly = check === '--check';

'@
$source = $source -replace '(?s)    await form\.locator\(.+?(?=  } finally \{\n    await browser\.close)', @'
    await withWebUntisCredentials({ school, vaultPath, apiWorkRoot }, async login => {
      await form.locator('input[type="text"]').fill(login.username);
      await form.locator('input[type="password"]').fill(login.password);
      await submit.click();
    });
    await exportOpenAbsences(page, outputFile, requestedClass);

'@
$source = $source -replace '(?s)openWebUntis\(\)\.catch\(error => \{.*?\}\);', @'
openWebUntis().catch(error => {
  const line = /(?:local-webuntis-download|webuntis-bericht-schooltool)\.cjs:(\d+):\d+/.exec(error?.stack ?? '')?.[1];
  const status = /\bHTTP (\d{3})\b/.exec(error?.message ?? '')?.[1];
  const credentialError = error?.code === 'WEBUNTIS_CREDENTIALS_UNAVAILABLE';
  console.error(`WEBUNTIS_EXPORT_FAILED step=${line ?? 'unknown'} status=${status ?? 'none'} credentials=${credentialError}`);
  process.exitCode = 1;
});
'@
if ($source -match 'bitwardenCli|readWebUntisLogin|reportFolder|requestedClass = classArg' -or
    $source -match '(?m)^\s*channel:' -or $source -notmatch '(?m)^\s*headless: true,' -or
    $source -notmatch 'await withWebUntisCredentials' -or $source -notmatch 'await writeFile\(outputFile' -or
    $source -notmatch 'await downloadAbsenceReport\(page\.context\(\), request\)' -or
    $source -notmatch "withMinorStudentsOnly: 'withMinorStudentsOnly1'") {
    throw 'Expected report-script adaptation did not apply.'
}

$candidate = Join-Path $directory ("install-" + [Guid]::NewGuid().ToString('N') + '.cjs')
try {
    [IO.File]::WriteAllText($candidate, $source)
    $node = (Get-Command node.exe -CommandType Application -TotalCount 1).Source
    & $node --check $candidate
    if ($LASTEXITCODE -ne 0) { throw 'Invalid JavaScript.' }
    Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'local-webuntis-download.cjs') -Destination $directory -Force
    [IO.File]::Move($candidate, (Join-Path $directory 'webuntis-bericht-schooltool.cjs'), $true)
    [IO.File]::WriteAllText(
        (Join-Path $directory 'installation.json'),
        (@{school = $School; temporaryRoot = (Get-Item -LiteralPath $TemporaryRoot).FullName} | ConvertTo-Json -Compress)
    )
} finally {
    if (Test-Path -LiteralPath $candidate) { Remove-Item -LiteralPath $candidate }
}
