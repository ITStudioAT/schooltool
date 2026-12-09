<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use Illuminate\Http\Request;
use ZipArchive;

class WindowsExplorerPackage
{
    private const LOCAL_NAME = 'Schooltool-Explorer-LOKAL-localhost-8000.zip';

    /** @return array{path: string, name: string}|null */
    public function localPilot(Request $request): ?array
    {
        $loopback = ['127.0.0.1', '::1'];
        if (! app()->isLocal() || $request->getSchemeAndHttpHost() !== 'http://localhost:8000'
            || ! in_array($request->server('REMOTE_ADDR'), $loopback, true)
            || ! in_array($request->ip(), $loopback, true)) {
            return null;
        }

        $path = storage_path('app/private/windows-explorer/'.self::LOCAL_NAME);
        $approval = @file_get_contents($path.'.sha256', false, null, 0, 128);
        if (! is_string($approval) || ! preg_match('/\A[a-f0-9]{64}\z/i', trim($approval))) {
            return null;
        }

        $actualHash = is_file($path) && is_readable($path) ? @hash_file('sha256', $path) : false;
        if ($actualHash === false || ! hash_equals(strtolower(trim($approval)), $actualHash)) {
            return null;
        }

        return ['path' => $path, 'name' => self::LOCAL_NAME];
    }

    /** @return array{path: string, name: string}|null */
    public function productionRelease(): ?array
    {
        if (! app()->isProduction()) {
            return null;
        }

        $version = config('schooltool.version');
        // The release source pins the digest after verifying the publisher signature.
        $hash = config('schooltool.windows_explorer_msix_sha256');
        if (! is_string($version) || ! preg_match('/\A\d+\.\d+\.\d+\z/', $version)
            || ! is_string($hash) || ! preg_match('/\A[a-f0-9]{64}\z/i', $hash)) {
            return null;
        }

        $hash = strtolower($hash);
        $path = storage_path("app/private/windows-explorer/releases/{$version}-{$hash}.msix");
        $actualHash = is_file($path) && is_readable($path) ? @hash_file('sha256', $path) : false;
        if ($actualHash === false || ! hash_equals($hash, $actualHash) || ! $this->matchesMsixRelease($path, $version)) {
            return null;
        }

        return ['path' => $path, 'name' => "Schooltool-Explorer-{$version}.msix"];
    }

    private function matchesMsixRelease(string $path, string $releaseVersion): bool
    {
        $archive = new ZipArchive;
        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }

        try {
            if ($archive->getFromName('AppxSignature.p7x', 4) !== 'PKCX') {
                return false;
            }
            $manifest = $archive->getFromName('AppxManifest.xml', 128 * 1024);
        } finally {
            $archive->close();
        }

        $document = new DOMDocument;
        if ($manifest === false || $manifest === '' || ! $document->loadXML($manifest, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return false;
        }

        $identity = $document->getElementsByTagNameNS('http://schemas.microsoft.com/appx/manifest/foundation/windows10', 'Identity')->item(0);
        if (! $identity instanceof DOMElement || $identity->getAttribute('Name') !== 'Schooltool.Explorer') {
            return false;
        }

        $packageVersion = $identity->getAttribute('Version');

        return str_starts_with($packageVersion, $releaseVersion.'.')
            && preg_match('/\A\d+\.\d+\.\d+\.\d+\z/', $packageVersion) === 1;
    }
}
