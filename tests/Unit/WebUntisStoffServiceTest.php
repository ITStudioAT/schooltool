<?php

use App\Services\WebUntisStoffService;
use App\Support\WebUntisTopic;
use Illuminate\Filesystem\Filesystem;

it('passes operating system variables explicitly and removes unrelated values from the Playwright environment', function () {
    $probeKey = 'SCHOOLTOOL_WEBUNTIS_TEST_PRIVATE_VALUE';
    $previousValue = getenv($probeKey);
    putenv($probeKey.'=synthetic-fixture');

    try {
        $service = new WebUntisStoffService(new Filesystem);
        $environment = (new ReflectionMethod($service, 'processEnvironment'))->invoke($service);
        $explicitPath = array_filter(
            $environment,
            fn ($value, $name) => strtoupper($name) === 'PATH' && is_string($value),
            ARRAY_FILTER_USE_BOTH,
        );

        expect(array_values($explicitPath))->toBe([getenv('PATH')])
            ->and($environment[$probeKey])->toBeFalse();
    } finally {
        putenv($previousValue === false ? $probeKey : $probeKey.'='.$previousValue);
    }
});

it('identifies equal WebUntis and Schooltool topic text independently of markup and whitespace', function () {
    expect(WebUntisTopic::fingerprint('<p>Audio&nbsp;bearbeiten</p><p><strong>Schnitt</strong></p>'))
        ->toBe(WebUntisTopic::fingerprint("Audio bearbeiten\nSchnitt"))
        ->toBe(WebUntisTopic::fingerprint('AudiobearbeitenSchnitt'))
        ->not->toBe(WebUntisTopic::fingerprint('Audio bearbeiten. Schnitt'));
});

it('ignores a compound hyphen and empty lines but keeps changed lesson content', function () {
    $schooltool = '<p>Aufbau einer Podcast Trennwand</p><p>Vorstellung Projekt: Bedeutung der IT (bereits 1 x verschoben)</p>';
    $webUntis = "Aufbau einer Podcast-Trennwand\n\nVorstellung Projekt: Bedeutung der IT (bereits 1x verschoben)";

    expect(WebUntisTopic::fingerprint($schooltool))
        ->toBe(WebUntisTopic::fingerprint($webUntis))
        ->not->toBe(WebUntisTopic::fingerprint(str_replace('1x', '2x', $webUntis)));
});
