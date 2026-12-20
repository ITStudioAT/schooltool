<?php

/**
 * LogController Tests
 *
 * Covers log access and deletion for super_admin only.
 */

use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->school = School::factory()->create();
    $this->schoolyear = Schoolyear::factory()->create(['school_id' => $this->school->id]);

    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

    $this->superAdmin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->superAdmin->assignRole('super_admin');

    $this->admin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->admin->assignRole('admin');

    $this->logPath = storage_path('logs/laravel.log');
    $this->backupPath = storage_path('logs/laravel_backup.log');

    $this->hadLog = file_exists($this->logPath);
    $this->originalLog = $this->hadLog ? file_get_contents($this->logPath) : null;
    $this->hadBackup = file_exists($this->backupPath);
    $this->originalBackup = $this->hadBackup ? file_get_contents($this->backupPath) : null;
});

afterEach(function () {
    if ($this->hadLog) {
        file_put_contents($this->logPath, $this->originalLog);
    } elseif (file_exists($this->logPath)) {
        @unlink($this->logPath);
    }

    if ($this->hadBackup) {
        file_put_contents($this->backupPath, $this->originalBackup);
    } elseif (file_exists($this->backupPath)) {
        @unlink($this->backupPath);
    }
});

test('log administration endpoints require authentication', function (string $method, string $uri) {
    $this->json($method, $uri)->assertUnauthorized();
})->with([
    'read log' => ['GET', '/api/admin/get_log'],
    'list logs' => ['GET', '/api/admin/list_logs'],
    'delete log' => ['DELETE', '/api/admin/delete_log'],
    'restart queues' => ['POST', '/api/admin/restart_queues'],
]);

test('log administration endpoints forbid the admin role', function (string $method, string $uri) {
    $this->actingAs($this->admin, 'sanctum')
        ->json($method, $uri)
        ->assertForbidden();
})->with([
    'read log' => ['GET', '/api/admin/get_log'],
    'list logs' => ['GET', '/api/admin/list_logs'],
    'delete log' => ['DELETE', '/api/admin/delete_log'],
    'restart queues' => ['POST', '/api/admin/restart_queues'],
]);

test('list_logs allows super administrators to list contained log files', function () {
    file_put_contents($this->logPath, "example\n");

    $this->actingAs($this->superAdmin, 'sanctum')
        ->getJson('/api/admin/list_logs')
        ->assertSuccessful()
        ->assertJsonFragment([
            'name' => 'laravel.log',
        ]);
});

test('get_log returns 404 when log is missing', function () {
    $movedLogs = [];
    foreach ((glob(storage_path('logs/laravel*.log')) ?: []) as $path) {
        $tempPath = $path.'.pest-hidden-'.uniqid();
        if (@rename($path, $tempPath)) {
            $movedLogs[] = [$tempPath, $path];
        }
    }

    try {
        $this->actingAs($this->superAdmin, 'sanctum');

        $this->getJson('/api/admin/get_log')
            ->assertStatus(404)
            ->assertJsonFragment(['error' => 'Log-Datei nicht gefunden']);
    } finally {
        foreach ($movedLogs as [$tempPath, $originalPath]) {
            if (file_exists($tempPath)) {
                @rename($tempPath, $originalPath);
            }
        }
    }
});

test('get_log returns content and headers', function () {
    $lines = [
        "line-1\n",
        "line-2\n",
        "line-3\n",
    ];
    file_put_contents($this->logPath, implode('', $lines));

    $this->actingAs($this->superAdmin, 'sanctum');

    $response = $this->get('/api/admin/get_log?lines=2&mode=last');

    $response->assertStatus(200)
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertHeader('X-Lines-Count', '2')
        ->assertHeader('X-Total-Lines', '3')
        ->assertHeader('X-Mode', 'last');

    expect($response->getContent())->toBe("line-2\nline-3\n");
});

test('get_log rejects unsafe or unbounded parameters', function (array $query, string $field) {
    file_put_contents($this->logPath, "line-1\n");

    $this->actingAs($this->superAdmin, 'sanctum')
        ->getJson('/api/admin/get_log?'.http_build_query($query))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'path traversal' => [['filename' => '../laravel.log'], 'filename'],
    'non-log file' => [['filename' => 'laravel.txt'], 'filename'],
    'zero lines' => [['lines' => 0], 'lines'],
    'too many lines' => [['lines' => 1001], 'lines'],
    'non-integer lines' => [['lines' => 'many'], 'lines'],
    'unknown mode' => [['mode' => 'all'], 'mode'],
]);

test('delete_log rejects missing or unsafe filenames without changing the current log', function (array $payload) {
    $content = "must remain\n";
    file_put_contents($this->logPath, $content);

    $this->actingAs($this->superAdmin, 'sanctum')
        ->deleteJson('/api/admin/delete_log', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('filename');

    expect(file_get_contents($this->logPath))->toBe($content);
})->with([
    'missing filename' => [[]],
    'path traversal' => [['filename' => '../laravel.log']],
    'Windows path traversal' => [['filename' => '..\\laravel.log']],
    'non-log extension' => [['filename' => 'laravel.txt']],
]);

test('delete_log removes only the selected file for super administrators', function () {
    $selected = storage_path('logs/selected-fixture.log');
    file_put_contents($selected, "selected\n");
    file_put_contents($this->backupPath, "other log\n");
    $filename = basename($selected);

    $this->actingAs($this->superAdmin, 'sanctum');

    try {
        $this->postJson('/api/admin/delete_log', ['filename' => $filename])->assertMethodNotAllowed();
        $this->deleteJson('/api/admin/delete_log', ['filename' => $filename])->assertNoContent();
        $this->deleteJson('/api/admin/delete_log', ['filename' => $filename])->assertNotFound();
        $this->getJson('/api/admin/list_logs')
            ->assertOk()
            ->assertJsonMissing(['name' => $filename])
            ->assertJsonFragment(['name' => 'laravel_backup.log']);
        $this->get('/api/admin/get_log?filename=laravel_backup.log')->assertOk()->assertContent("other log\n");

        expect(is_file($selected))->toBeFalse();
    } finally {
        if (is_file($selected)) {
            unlink($selected);
        }
    }
});

test('delete_log rejects a directory with a log filename', function () {
    file_put_contents($this->logPath, "existing application log\n");
    $directory = storage_path('logs/directory-fixture.log');
    mkdir($directory);

    try {
        $this->actingAs($this->superAdmin, 'sanctum')
            ->deleteJson('/api/admin/delete_log', ['filename' => basename($directory)])
            ->assertNotFound();

        expect(is_dir($directory))->toBeTrue()
            ->and(file_get_contents($this->logPath))->toBe("existing application log\n");
    } finally {
        rmdir($directory);
    }
});

test('delete_log rejects a symbolic link and preserves its target', function () {
    $target = storage_path('outside.log');
    $link = storage_path('logs/symlink-fixture.log');
    file_put_contents($target, 'outside log');

    try {
        if (! @symlink($target, $link)) {
            $this->markTestSkipped('File symlinks are unavailable on this system.');
        }

        $this->actingAs($this->superAdmin, 'sanctum')
            ->deleteJson('/api/admin/delete_log', ['filename' => basename($link)])
            ->assertNotFound();

        expect(is_link($link))->toBeTrue()
            ->and(file_get_contents($target))->toBe('outside log');
    } finally {
        if (is_link($link)) {
            unlink($link);
        }
        unlink($target);
    }
});

test('log previews use bounded reads and prevent browser caching', function () {
    file_put_contents($this->logPath, "first\nsecond\nlast");
    $this->actingAs($this->superAdmin, 'sanctum')->get('/api/admin/get_log?mode=last&lines=1')
        ->assertOk()->assertContent('last')->assertHeader('X-Total-Lines', '3')
        ->assertHeader('Cache-Control', 'no-store, private');

    file_put_contents($this->logPath, "first\n".str_repeat('a', 2 * 1024 * 1024)."\nlast\n");
    $this->get('/api/admin/get_log?mode=first&lines=1')->assertOk()->assertContent("first\n")
        ->assertHeader('X-Log-Truncated', 'true')->assertHeaderMissing('X-Total-Lines');
    $this->get('/api/admin/get_log?mode=last&lines=1')->assertOk()->assertContent("last\n")
        ->assertHeader('X-Log-Truncated', 'true')->assertHeaderMissing('X-Total-Lines');
});

test('restart_queues restarts workers and terminates Horizon without clearing application cache', function () {
    Artisan::shouldReceive('call')->once()->with('queue:restart')->andReturn(0);
    Artisan::shouldReceive('call')->once()->with('horizon:terminate')->andReturn(0);

    $this->actingAs($this->superAdmin, 'sanctum')
        ->postJson('/api/admin/restart_queues')
        ->assertNoContent();
});

test('restart_queues still returns success when Horizon termination fails', function () {
    Artisan::shouldReceive('call')->once()->with('queue:restart')->andReturn(0);
    Artisan::shouldReceive('call')
        ->once()
        ->with('horizon:terminate')
        ->andThrow(new RuntimeException('Horizon unavailable'));

    $this->actingAs($this->superAdmin, 'sanctum')
        ->postJson('/api/admin/restart_queues')
        ->assertNoContent();
});
