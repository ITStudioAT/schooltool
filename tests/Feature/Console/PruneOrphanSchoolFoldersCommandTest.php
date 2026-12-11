<?php

use App\Models\School;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
});

it('lists orphan candidates without starting their quarantine waiting period in dry-run mode', function () {
    $school = School::factory()->create();

    Storage::makeDirectory("{$school->id}/temp");
    Storage::makeDirectory('999/temp');
    Storage::makeDirectory('materials/schools/999');
    Storage::makeDirectory('materials/temp/999');

    $this->artisan('private:prune-orphan-school-folders --dry-run')
        ->expectsOutputToContain('Orphan candidates:')
        ->expectsOutputToContain('Dry-run mode: no files were changed.')
        ->assertExitCode(0);

    $this->travel(2)->days();
    $this->artisan('private:prune-orphan-school-folders')->expectsOutputToContain('Quarantined folders: 0')->assertSuccessful();

    expect(Storage::disk('local')->directoryExists('999'))->toBeTrue()
        ->and(Storage::disk('local')->directoryExists('materials/schools/999'))->toBeTrue()
        ->and(Storage::disk('local')->directoryExists('materials/temp/999'))->toBeTrue()
        ->and(Storage::disk('local')->directoryExists((string) $school->id))->toBeTrue();
});

it('quarantines repeated orphan candidates and retains active and archived school folders', function () {
    $school = School::factory()->create();
    $archived = School::factory()->create();
    $archived->delete();

    Storage::makeDirectory("{$school->id}/temp");
    Storage::makeDirectory("{$school->id}/excel");
    Storage::makeDirectory("{$school->id}/pdf");
    Storage::makeDirectory("materials/schools/{$school->id}");
    Storage::makeDirectory("materials/temp/{$school->id}");
    Storage::put("{$archived->id}/excel/archive.xlsx", 'retained');
    Storage::put("materials/schools/{$archived->id}/file.pdf", 'retained');
    Storage::put("materials/temp/{$archived->id}/draft.pdf", 'retained');

    Storage::makeDirectory('999/temp');
    Storage::makeDirectory('999/excel');
    Storage::makeDirectory('materials/schools/999');
    Storage::makeDirectory('materials/temp/999');
    Storage::makeDirectory('temp/testing-run');
    Storage::put('999/excel/example.xlsx', 'kept-data');
    Storage::put('materials/schools/999/file.pdf', 'kept-material');
    Storage::put('materials/temp/999/draft.pdf', 'kept-draft');

    $this->artisan('private:prune-orphan-school-folders')
        ->expectsOutputToContain('Quarantined folders: 0')
        ->assertSuccessful();
    Storage::disk('local')->assertExists(['999/excel/example.xlsx', 'materials/schools/999/file.pdf', 'materials/temp/999/draft.pdf']);
    $this->travel(24)->hours();
    $this->artisan('private:prune-orphan-school-folders')
        ->expectsOutputToContain('Quarantined folders: 3')
        ->assertSuccessful();

    expect(Storage::disk('local')->directoryExists((string) $school->id))->toBeTrue()
        ->and(Storage::disk('local')->directoryExists("materials/schools/{$school->id}"))->toBeTrue()
        ->and(Storage::disk('local')->directoryExists("materials/temp/{$school->id}"))->toBeTrue()
        ->and(Storage::disk('local')->directoryExists('999'))->toBeFalse()
        ->and(Storage::disk('local')->directoryExists('materials/schools/999'))->toBeFalse()
        ->and(Storage::disk('local')->directoryExists('materials/temp/999'))->toBeFalse()
        ->and(Storage::disk('local')->directoryExists('temp/testing-run'))->toBeTrue();
    Storage::disk('local')->assertExists([
        "{$archived->id}/excel/archive.xlsx",
        "materials/schools/{$archived->id}/file.pdf",
        "materials/temp/{$archived->id}/draft.pdf",
    ]);
    $this->artisan('private:prune-orphan-school-folders --dry-run')
        ->expectsOutputToContain('Retained quarantine paths:')
        ->expectsOutputToContain('materials/schools/999')
        ->assertSuccessful();
    $this->travel(500)->days();
    $this->artisan('private:prune-orphan-school-folders')->assertSuccessful();
    $this->artisan('private:prune-orphan-school-folders --restore=materials/schools/999')->assertSuccessful();

    expect(Storage::get('materials/schools/999/file.pdf'))->toBe('kept-material');
});

it('keeps a folder when its school reappears during the waiting period and recovers retained folders for a known school', function () {
    School::factory()->create();
    Storage::put('999/pdf/report.pdf', 'current-data');
    Storage::put('1000/excel/report.xlsx', 'retained-data');

    $this->artisan('private:prune-orphan-school-folders')->assertSuccessful();
    School::factory()->create(['id' => 999]);
    $this->travel(24)->hours();
    $this->artisan('private:prune-orphan-school-folders')->expectsOutputToContain('Quarantined folders: 1')->assertSuccessful();
    Storage::assertMissing('1000/excel/report.xlsx');
    expect(Storage::get('999/pdf/report.pdf'))->toBe('current-data');

    $reappeared = School::factory()->create(['id' => 1000]);
    $reappeared->delete();
    $this->artisan('private:prune-orphan-school-folders')->expectsOutputToContain('Restored folders: 1')->assertSuccessful();

    expect(Storage::get('1000/excel/report.xlsx'))->toBe('retained-data');
});

it('retains both copies when the original path has new content and rejects paths outside the defined school roots', function () {
    School::factory()->create();
    Storage::put('materials/temp/999/draft.pdf', 'earlier-data');
    $this->artisan('private:prune-orphan-school-folders')->assertSuccessful();
    $this->travel(24)->hours();
    $this->artisan('private:prune-orphan-school-folders')->assertSuccessful();

    School::factory()->create(['id' => 999]);
    Storage::put('materials/temp/999/draft.pdf', 'new-data');
    $this->artisan('private:prune-orphan-school-folders')->expectsOutputToContain('Folders requiring review:')->assertFailed();
    $this->artisan('private:prune-orphan-school-folders --restore=materials/temp/../999')->assertFailed();
    $this->artisan('private:prune-orphan-school-folders --dry-run --restore=materials/temp/999')
        ->expectsOutputToContain('The active and retained copies were both preserved.')
        ->assertFailed();
    $this->artisan('private:prune-orphan-school-folders --restore=materials/temp/999')->assertFailed();

    expect(Storage::get('materials/temp/999/draft.pdf'))->toBe('new-data');
    Storage::delete('materials/temp/999/draft.pdf');
    Storage::deleteDirectory('materials/temp/999');
    $this->artisan('private:prune-orphan-school-folders --dry-run --restore=materials/temp/999')
        ->expectsOutputToContain('Restore target available: materials/temp/999')
        ->assertSuccessful();
    Storage::assertMissing('materials/temp/999/draft.pdf');
    $this->artisan('private:prune-orphan-school-folders --restore=materials/temp/999')->assertSuccessful();

    expect(Storage::get('materials/temp/999/draft.pdf'))->toBe('earlier-data');
});

it('fails closed on an empty school database rather than moving every school folder', function () {
    Storage::put('999/private.txt', 'original');

    $this->artisan('private:prune-orphan-school-folders')
        ->expectsOutputToContain('The schools table is empty.')
        ->assertFailed();

    expect(Storage::get('999/private.txt'))->toBe('original');
});
