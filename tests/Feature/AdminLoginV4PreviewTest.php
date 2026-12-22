<?php

it('advertises the V4 login design only on the local loopback preview', function (string $boundary, bool $enabled): void {
    $previousEnvironment = app()->environment();
    config(['app.url' => 'http://localhost:8000']);
    $this->withoutVite()->withServerVariables([
        'SERVER_ADDR' => $boundary === 'public listener' ? '0.0.0.0' : '127.0.0.1',
        'REMOTE_ADDR' => '127.0.0.1',
    ]);

    if ($boundary === 'proxy') {
        $this->withHeader('X-Forwarded-For', '192.0.2.1');
    }
    if ($boundary === 'production') {
        app()->instance('env', 'production');
    }

    try {
        $response = $this->get('http://localhost:8000/admin/login')->assertOk();
        $enabled
            ? $response->assertSee('schooltool-local-admin-login-v4')
            : $response->assertDontSee('schooltool-local-admin-login-v4');
    } finally {
        app()->instance('env', $previousEnvironment);
    }
})->with([
    'local loopback' => ['loopback', true],
    'forwarded request' => ['proxy', false],
    'public listener' => ['public listener', false],
    'production' => ['production', false],
]);
