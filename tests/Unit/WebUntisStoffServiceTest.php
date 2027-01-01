<?php

use App\Services\WebUntisStoffService;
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
