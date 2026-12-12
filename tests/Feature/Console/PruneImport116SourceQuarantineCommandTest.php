<?php

use App\Models\Import116Run;
use App\Models\School;
use App\Models\Schoolyear;
use App\Services\Import116SourceArchive;
use App\Services\Import116SourceQuarantine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function retentionFixture(School $school, int $schoolyearId, int $runId): array
{
    $schoolId = $school->id;
    $relative = "app/private/$schoolId/import116-sources/$schoolyearId/fixture-$runId.xlsx";
    $original = storage_path($relative);
    File::ensureDirectoryExists(dirname($original));
    File::put($original, "Synthetic import source $runId");
    $run = new Import116Run(['school_id' => $schoolId, 'schoolyear_id' => $schoolyearId, 'source_path' => $relative]);
    $run->id = $runId;
    DB::transaction(function () use ($schoolId, $run): void {
        School::query()->lockForUpdate()->findOrFail($schoolId);
        expect(app(Import116SourceQuarantine::class)->retainAfterHistoryDeletion($run)['state'])->toBe('quarantined');
    });

    $vault = storage_path("app/private/$schoolId/.import116-source-quarantine/$schoolyearId/$runId");

    return ['relative' => $relative, 'original' => $original, 'vault' => $vault,
        'manifest' => "$vault/manifest.encrypted", 'source' => "$vault/source.xlsx"];
}

function retentionFixtureManifest(string $path): array
{
    return json_decode(Crypt::decryptString(File::get($path)), true, flags: JSON_THROW_ON_ERROR);
}

function writeRetentionFixtureManifest(string $path, array $data): void
{
    File::put($path, Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR)));
}

beforeEach(function () {
    $this->freezeSecond();
    $this->retentionStorage = storage_path('import116-retention-'.Str::uuid());
    File::ensureDirectoryExists($this->retentionStorage);
    app()->useStoragePath($this->retentionStorage);
    $this->school = School::factory()->create();
    $this->year = Schoolyear::factory()->create(['school_id' => $this->school->id]);
});

afterEach(function () {
    File::deleteDirectory($this->retentionStorage);
});

it('inspects without mutation and prunes verified expired sources only in the selected school', function () {
    $first = retentionFixture($this->school, $this->year->id, 1001);
    $otherSchool = School::factory()->create();
    $otherYear = Schoolyear::factory()->create(['school_id' => $otherSchool->id]);
    $other = retentionFixture($otherSchool, $otherYear->id, 1002);
    $untracked = $first['vault'].'/untracked.txt';
    $unrelatedArchive = dirname($first['original']).'/unrelated.xlsx';
    File::put($untracked, 'Outside the quarantine record');
    File::put($unrelatedArchive, 'Outside the quarantine');
    $envelope = File::get($first['manifest']);
    $schoolOption = ['--school' => $this->school->id];

    $this->artisan('private:prune-import116-sources', $schoolOption)->expectsOutputToContain('retained')->assertSuccessful();
    expect(retentionFixtureManifest($first['manifest'])['purge_after'])->toBe(now()->addDays(90)->getTimestamp());

    $this->travel(91)->days();
    $this->artisan('private:prune-import116-sources', $schoolOption)->expectsOutputToContain('eligible')->assertSuccessful();
    expect(File::get($first['manifest']))->toBe($envelope)
        ->and(is_file($first['source']))->toBeTrue();

    $this->artisan('private:prune-import116-sources', [...$schoolOption, '--apply' => true])
        ->expectsOutputToContain('purged')->assertSuccessful();
    expect(is_file($first['source']))->toBeFalse()
        ->and(is_file($first['manifest']))->toBeFalse()
        ->and(File::get($untracked))->toBe('Outside the quarantine record')
        ->and(File::get($unrelatedArchive))->toBe('Outside the quarantine')
        ->and(is_file($other['source']))->toBeTrue()
        ->and(iterator_to_array(app(Import116SourceQuarantine::class)->maintain(true, $this->school->id)))->toBe([]);
});

it('gives legacy verified sources a full retention window before they can be pruned', function () {
    $fixture = retentionFixture($this->school, $this->year->id, 1003);
    $old = retentionFixtureManifest($fixture['manifest']);
    unset($old['purge_after']);
    writeRetentionFixtureManifest($fixture['manifest'], $old);
    touch($fixture['source'], now()->subYears(2)->getTimestamp());

    $service = app(Import116SourceQuarantine::class);
    $statuses = fn (bool $apply): array => iterator_to_array($service->maintain($apply, $this->school->id));
    expect($statuses(false)[0]['status'])->toBe('legacy')
        ->and(retentionFixtureManifest($fixture['manifest']))->toBe($old)
        ->and($statuses(true)[0]['status'])->toBe('enrolled')
        ->and(retentionFixtureManifest($fixture['manifest'])['purge_after'])->toBe(now()->addDays(90)->getTimestamp());

    $this->travel(89)->days();
    expect($statuses(true)[0]['status'])->toBe('retained')
        ->and($service->restore($this->school->id, $this->year->id, 1003))->toBeTrue();
    $plaintext = app(Import116SourceArchive::class)->materialize($fixture['original']);
    try {
        expect(File::get($plaintext))->toBe('Synthetic import source 1003');
    } finally {
        File::delete($plaintext);
    }
});

it('gives legacy active sources a fresh retention window and preserves running imports', function () {
    $scope = ['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id];
    $directory = "app/private/{$scope['school_id']}/import116-sources/{$scope['schoolyear_id']}";
    File::ensureDirectoryExists(storage_path($directory));
    $archives = app(Import116SourceArchive::class);
    foreach (['recent', 'legacy', 'expired', 'running'] as $name) {
        $absolute = storage_path("$directory/$name.xlsx");
        File::put($absolute, "$name fixture");
        if ($name === 'expired') {
            $archives->seal($absolute, $absolute);
        }
        touch($absolute, now()->subDays($name === 'recent' ? 1 : 100)->timestamp);
        Import116Run::query()->create($scope + [
            'source_path' => "$directory/$name.xlsx",
            'status' => $name === 'running' ? 'running' : 'completed',
            'started_at' => now()->subDays($name === 'recent' ? 1 : 100),
        ]);
    }
    $options = ['--school' => $this->school->id];
    $this->artisan('private:prune-import116-sources', $options)
        ->expectsOutputToContain('active_encryption_due')->expectsOutputToContain('active_purge_due')->assertSuccessful();
    expect(File::get(storage_path("$directory/legacy.xlsx")))->toBe('legacy fixture')
        ->and(is_file(storage_path("$directory/expired.xlsx")))->toBeTrue();

    $this->artisan('private:prune-import116-sources', $options + ['--apply' => true])
        ->expectsOutputToContain('active_encrypted')->expectsOutputToContain('active_purged')->assertSuccessful();
    expect($archives->isEncrypted(storage_path("$directory/recent.xlsx")))->toBeTrue()
        ->and($archives->isEncrypted(storage_path("$directory/legacy.xlsx")))->toBeTrue()
        ->and($archives->isEncrypted(storage_path("$directory/running.xlsx")))->toBeTrue()
        ->and(is_file(storage_path("$directory/expired.xlsx")))->toBeFalse()
        ->and(Import116Run::query()->count())->toBe(4);
    $this->travel(91)->days();
    $this->artisan('private:prune-import116-sources', $options + ['--apply' => true])
        ->expectsOutputToContain('active_purged')->assertSuccessful();
    expect(is_file(storage_path("$directory/legacy.xlsx")))->toBeFalse()
        ->and(is_file(storage_path("$directory/running.xlsx")))->toBeTrue();
});

it('can migrate previously expired accessible sources without purging them', function () {
    $quarantine = retentionFixture($this->school, $this->year->id, 1009);
    File::put($quarantine['source'], 'Legacy quarantine fixture');
    $manifest = retentionFixtureManifest($quarantine['manifest']);
    $manifest['sha256'] = hash_file('sha256', $quarantine['source']);
    $manifest['purge_after'] = now()->subDay()->timestamp;
    writeRetentionFixtureManifest($quarantine['manifest'], $manifest);
    $relative = dirname($quarantine['relative']).'/still-needed.xlsx';
    $active = storage_path($relative);
    File::put($active, 'Legacy active fixture');
    Import116Run::query()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->year->id,
        'source_path' => $relative,
        'status' => 'completed',
        'started_at' => now()->subDays(100),
    ]);

    $command = 'private:prune-import116-sources';
    $options = ['--school' => $this->school->id, '--encrypt-only' => true];
    $this->artisan($command, ['--encrypt-only' => true])->assertExitCode(2);
    $this->artisan($command, $options)->expectsOutputToContain('quarantine_encryption_due')->assertSuccessful();
    expect(File::get($quarantine['source']))->toBe('Legacy quarantine fixture');
    $this->artisan($command, $options + ['--apply' => true])->expectsOutputToContain('quarantine_encrypted')->assertSuccessful();
    $archives = app(Import116SourceArchive::class);
    expect($archives->isEncrypted($active))->toBeTrue()
        ->and($archives->isEncrypted($quarantine['source']))->toBeTrue();
    expect(app(Import116SourceQuarantine::class)->restore($this->school->id, $this->year->id, 1009))->toBeTrue();
    $plaintext = $archives->materialize($quarantine['original']);
    try {
        expect(File::get($plaintext))->toBe('Legacy quarantine fixture');
    } finally {
        File::delete($plaintext);
    }
});

it('preserves live references and unverifiable records for review', function () {
    $referenced = retentionFixture($this->school, $this->year->id, 1004);
    $corrupt = retentionFixture($this->school, $this->year->id, 1005);
    $wrongScope = retentionFixture($this->school, $this->year->id, 1006);
    $noManifest = retentionFixture($this->school, $this->year->id, 1007);
    Import116Run::query()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->year->id,
        'source_path' => $referenced['relative'], 'status' => 'completed', 'started_at' => now(),
    ]);
    File::put($corrupt['source'], 'Different synthetic content');
    $manifest = retentionFixtureManifest($wrongScope['manifest']);
    $manifest['scope'][2] = 1007;
    writeRetentionFixtureManifest($wrongScope['manifest'], $manifest);
    File::delete($noManifest['manifest']);
    $this->travel(91)->days();

    $statuses = collect(app(Import116SourceQuarantine::class)->maintain(onlySchool: $this->school->id))->pluck('status', 'run_id');
    expect($statuses->all())->toBe([1004 => 'referenced', 1005 => 'review', 1006 => 'review', 1007 => 'review']);
    $this->artisan('private:prune-import116-sources', ['--apply' => true, '--school' => $this->school->id])
        ->expectsOutputToContain('referenced')->expectsOutputToContain('review')->assertFailed();
    foreach ([$referenced, $corrupt, $wrongScope] as $entry) {
        expect(is_file($entry['source']))->toBeTrue()->and(is_file($entry['manifest']))->toBeTrue();
    }
    expect(is_file($noManifest['source']))->toBeTrue();
});

it('can safely finish a previous verified purge after the source has been removed', function () {
    $fixture = retentionFixture($this->school, $this->year->id, 1008);
    $data = retentionFixtureManifest($fixture['manifest']);
    $data['purging'] = true;
    writeRetentionFixtureManifest($fixture['manifest'], $data);
    File::delete($fixture['source']);
    $this->travel(91)->days();

    $service = app(Import116SourceQuarantine::class);
    expect($service->restore($this->school->id, $this->year->id, 1008))->toBeFalse()
        ->and(iterator_to_array($service->maintain(true, $this->school->id))[0]['status'])->toBe('purged')
        ->and(is_file($fixture['manifest']))->toBeFalse()
        ->and(iterator_to_array($service->maintain(true, $this->school->id)))->toBe([]);
});
