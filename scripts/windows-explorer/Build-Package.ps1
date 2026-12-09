[CmdletBinding()]
param(
    [Parameter(Mandatory)]
    [Uri]$Origin,
    [switch]$LocalPilot,
    [ValidateSet('Zip', 'Msix')]
    [string]$Format = 'Zip',
    [string]$Destination,
    [string]$Publisher,
    [ValidatePattern('^\d+\.\d+\.\d+\.\d+$')]
    [string]$PackageVersion,
    [string]$MakeAppx
)

$ErrorActionPreference = 'Stop'
if (-not $Origin.IsAbsoluteUri -or $Origin.AbsolutePath -ne '/' -or $Origin.Query -or $Origin.Fragment -or $Origin.UserInfo) {
    throw 'Specify a Schooltool origin, such as https://schooltool.example, with no path or credentials.'
}
if ($Origin.Scheme -ne 'https' -and (-not $LocalPilot -or -not $Origin.IsLoopback -or $Origin.Scheme -ne 'http')) {
    throw 'Use HTTPS. The local pilot may use only an HTTP loopback origin.'
}
$extension = '.' + $Format.ToLowerInvariant()
if (-not $Destination) {
    $Destination = Join-Path $PSScriptRoot "../../storage/app/private/windows-explorer/Schooltool-Explorer$extension"
}
$output = [IO.Path]::GetFullPath($Destination)
if ([IO.Path]::GetExtension($output) -ne $extension) {
    throw "The output file must have the $extension extension."
}
$compilerOptions = @()
if ($Format -eq 'Msix') {
    if (-not $Publisher -or -not $PackageVersion) {
        throw 'Specify the approved signing certificate subject and a four-part package version.'
    }
    if (-not $MakeAppx) {
        $MakeAppx = (Get-Command makeappx.exe -CommandType Application -ErrorAction SilentlyContinue).Source
    }
    if (-not $MakeAppx -or -not (Test-Path -LiteralPath $MakeAppx -PathType Leaf)) {
        throw 'Provide the Windows SDK MakeAppx.exe path with -MakeAppx.'
    }
    $compilerOptions = @('/define:SCHOOLTOOL_MANAGED_PACKAGE')
}

function Export-Logo([string]$Source, [string]$Target, [int]$Size) {
    $sourceIcon = [Drawing.Icon]::new($Source, $Size, $Size)
    $canvas = [Drawing.Bitmap]::new($Size, $Size)
    $bitmap = $sourceIcon.ToBitmap()
    $graphics = [Drawing.Graphics]::FromImage($canvas)
    try {
        $graphics.InterpolationMode = [Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
        $graphics.DrawImage($bitmap, 0, 0, $Size, $Size)
        $canvas.Save($Target, [Drawing.Imaging.ImageFormat]::Png)
    } finally {
        $graphics.Dispose()
        $bitmap.Dispose()
        $canvas.Dispose()
        $sourceIcon.Dispose()
    }
}

$csc = Join-Path $env:WINDIR 'Microsoft.NET/Framework64/v4.0.30319/csc.exe'
if (-not (Test-Path -LiteralPath $csc -PathType Leaf)) {
    throw 'The Windows .NET Framework 4.x x64 compiler is required.'
}

$directory = Join-Path ([IO.Path]::GetTempPath()) ('SchooltoolExplorerBuild-' + [guid]::NewGuid().ToString('N'))
$payload = Join-Path $directory 'payload'
$null = [IO.Directory]::CreateDirectory($payload)
$settings = Join-Path $directory 'BuildSettings.cs'
$exe = Join-Path $payload 'Schooltool-Explorer.exe'
$icon = Join-Path $payload 'schooltool.ico'
$manifestFile = Join-Path $payload 'AppxManifest.xml'
$assets = Join-Path $payload 'Assets'
$artifact = Join-Path $directory "Schooltool-Explorer$extension"
$logos = @{ 'StoreLogo.png' = 50; 'SmallLogo.png' = 44; 'Logo.png' = 150 }
$originText = $Origin.GetLeftPart([UriPartial]::Authority)
try {
    @"
namespace Schooltool.Explorer
{
    internal static class BuildSettings
    {
        internal const string Origin = "$originText";
        internal const string SetupUrl = Origin + "/admin/speicher/windows-explorer";
    }
}
"@ | Set-Content -LiteralPath $settings -Encoding utf8

    Copy-Item -LiteralPath (Join-Path $PSScriptRoot '../../public/documentation/img/schooltool.ico') -Destination $icon
    $sources = 'ExplorerApi.cs', 'CloudProjection.cs', 'LocalMirror.cs', 'ExplorerShell.cs', 'Program.cs' | ForEach-Object { Join-Path $PSScriptRoot $_ }
    $applicationManifest = Join-Path $PSScriptRoot 'Schooltool-Explorer.manifest'
    & $csc /nologo /target:winexe /platform:x64 /optimize+ /codepage:65001 "/out:$exe" "/win32icon:$icon" "/win32manifest:$applicationManifest" /r:System.Net.Http.dll /r:System.Web.Extensions.dll /r:System.Security.dll @compilerOptions $settings @sources
    if ($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath $exe -PathType Leaf)) {
        throw 'The Schooltool Explorer client did not compile.'
    }

    if ($Format -eq 'Msix') {
        Add-Type -AssemblyName System.Drawing
        $null = [IO.Directory]::CreateDirectory($assets)
        foreach ($logo in $logos.GetEnumerator()) {
            Export-Logo $icon (Join-Path $assets $logo.Key) $logo.Value
        }
        $manifest = [Xml.XmlDocument]::new()
        $manifest.Load((Join-Path $PSScriptRoot 'AppxManifest.xml'))
        $manifest.Package.Identity.SetAttribute('Publisher', $Publisher)
        $manifest.Package.Identity.SetAttribute('Version', $PackageVersion)
        $manifest.Save($manifestFile)
        & $MakeAppx pack /h SHA256 /o /d $payload /p $artifact
        if ($LASTEXITCODE -ne 0) {
            throw 'Windows SDK manifest validation or MSIX packaging failed.'
        }
    } else {
        Compress-Archive -LiteralPath @($exe, $icon) -DestinationPath $artifact
    }
    $null = [IO.Directory]::CreateDirectory([IO.Path]::GetDirectoryName($output))
    Copy-Item -LiteralPath $artifact -Destination $output -Force
    Get-FileHash -LiteralPath $output -Algorithm SHA256
} finally {
    foreach ($name in $logos.Keys) {
        if ([IO.Directory]::Exists($assets)) {
            [IO.File]::Delete((Join-Path $assets $name))
        }
    }
    if ([IO.Directory]::Exists($assets)) {
        [IO.Directory]::Delete($assets)
    }
    foreach ($ownedFile in @($settings, $exe, $icon, $manifestFile, $artifact)) {
        [IO.File]::Delete($ownedFile)
    }
    [IO.Directory]::Delete($payload)
    [IO.Directory]::Delete($directory)
}
