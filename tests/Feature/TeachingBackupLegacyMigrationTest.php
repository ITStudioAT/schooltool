<?php

use App\Models\School;
use App\Models\Schoolyear;
use App\Models\TeachingBackup;
use App\Services\TeachingBackupArchiveWriter;
use App\Services\TeachingBackupEnvelope;
use App\Services\TeachingBackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function storeLegacyTeachingBackupFixture(string $name, bool $wrongScope = false): TeachingBackup
{
    $school = School::factory()->create();
    $schoolyear = Schoolyear::factory()->create(['school_id' => $school->id]);
    $path = "teaching-backups/{$school->id}/{$schoolyear->id}/{$name}";
    $zip = str_ends_with($name, '.zip');
    $payload = [
        'meta' => [
            'format_version' => $zip ? TeachingBackupArchiveWriter::FORMAT_VERSION : 1,
            'created_at' => now()->toISOString(),
            'scope' => 'active_school_and_active_schoolyear',
            'school_id' => $wrongScope ? $school->id + 1 : $school->id,
            'schoolyear_id' => $schoolyear->id,
        ],
        'tables' => array_replace(array_fill_keys($zip ? TeachingBackupArchiveWriter::TABLE_NAMES : TeachingBackupArchiveWriter::LEGACY_TABLE_NAMES, []), [
            'schools' => [['id' => $school->id]],
            'schoolyears' => [['id' => $schoolyear->id, 'school_id' => $school->id]],
        ]),
        'files' => [],
    ];
    if ($zip) {
        app(TeachingBackupArchiveWriter::class)->write($payload, 'local', $path);
    } else {
        Storage::disk('local')->put($path, json_encode($payload, JSON_THROW_ON_ERROR));
    }

    return TeachingBackup::query()->create([
        'school_id' => $school->id, 'schoolyear_id' => $schoolyear->id,
        'disk' => 'local', 'path' => $path, 'filename' => $name, 'summary' => [],
    ]);
}

it('inventories and verifies signed replacements before switching legacy JSON and ZIP backups', function (string $name) {
    $disk = Storage::fake('local');
    $backup = storeLegacyTeachingBackupFixture($name);
    $original = $backup->path;
    $bytes = $disk->get($original);

    $this->artisan('teaching:backup-migrate-legacy', ['school' => $backup->school_id])
        ->expectsOutputToContain('legacy candidate')
        ->assertSuccessful();
    $this->artisan('teaching:backup-migrate-legacy', ['school' => $backup->school_id, '--apply' => true])
        ->assertExitCode(2);
    expect($backup->refresh()->path)->toBe($original);
    $this->artisan('teaching:backup-migrate-legacy', [
        'school' => $backup->school_id, '--id' => [(string) $backup->id], '--apply' => true,
    ])->assertSuccessful();

    $backup->refresh();
    expect($backup->path)->toEndWith('.'.TeachingBackupEnvelope::EXTENSION)
        ->and($disk->get($original))->toBe($bytes)
        ->and($backup->summary['archive_integrity']['origin'])->toBe('legacy')
        ->and($backup->summary['archive_integrity']['sha256'])->toBe(hash('sha256', $bytes))
        ->and(app(TeachingBackupService::class)->deleteWhenIdle($backup))->toBeFalse();
    $protected = $disk->get($backup->path);
    expect($protected)->toStartWith(TeachingBackupEnvelope::MAGIC);
    app(TeachingBackupService::class)->assertRestorable($backup);

    $arguments = ['school' => $backup->school_id, '--id' => [(string) $backup->id], '--remove-source' => true];
    $disk->put($backup->path, substr($protected, 0, -1));
    $this->artisan('teaching:backup-migrate-legacy', $arguments)->assertFailed();
    expect($disk->get($original))->toBe($bytes);

    $disk->put($backup->path, $protected);
    $this->artisan('teaching:backup-migrate-legacy', $arguments)->assertSuccessful();
    $disk->assertMissing($original);
    expect($backup->refresh()->summary)->not->toHaveKey('legacy_migration_source');
    $this->artisan('teaching:backup-migrate-legacy', $arguments)->assertSuccessful();
})->with(['legacy.json', 'legacy.zip']);

it('keeps the original and the pointer when the legacy backup cannot be verified', function () {
    $disk = Storage::fake('local');
    $backup = storeLegacyTeachingBackupFixture('other-scope.json', wrongScope: true);
    $original = $backup->path;
    $bytes = $disk->get($original);

    $service = app(TeachingBackupService::class);
    $preview = $service->preview($backup);
    expect($preview['validation']['is_valid'])->toBeFalse()
        ->and($preview['archive_provenance']['legacy_archive_sha256'])->toBe(hash('sha256', $bytes));
    expect(fn () => $service->assertAuthorizedRestoreSource($backup, hash('sha256', $bytes)))
        ->toThrow(JsonException::class, 'The backup belongs to a different school or schoolyear.');

    $this->artisan('teaching:backup-migrate-legacy', [
        'school' => $backup->school_id + 1, '--id' => [(string) $backup->id], '--apply' => true,
    ])->assertFailed();
    $this->artisan('teaching:backup-migrate-legacy', [
        'school' => $backup->school_id, '--id' => [(string) $backup->id], '--apply' => true,
    ])->assertFailed();

    expect($backup->refresh()->path)->toBe($original)
        ->and($disk->allFiles())->toBe([$original])
        ->and($disk->get($original))->toBe($bytes);
});
