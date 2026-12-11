<?php

use App\Models\PersonalTeachingBackup;
use App\Models\School;
use App\Models\User;
use App\Services\PersonalTeachingBackupEncryption;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'personal_teaching_backups.active_key' => 'current-personal-key',
        'personal_teaching_backups.keys' => json_encode(['current-personal-key' => base64_encode(random_bytes(32))], JSON_THROW_ON_ERROR),
    ]);
    $this->school = School::factory()->create();
    $this->owner = User::factory()->create(['school_id' => $this->school->id]);
    $this->payload = [
        'version' => 1,
        'user_id' => $this->owner->id,
        'school_id' => $this->school->id,
        'tables' => ['teaching_courses' => [['id' => 13, 'title' => 'Synthetische Übung']]],
        'settings' => [],
        'files' => [],
    ];
    $this->legacy = Crypt::encryptString(json_encode($this->payload, JSON_THROW_ON_ERROR));
    $this->backupId = DB::table('personal_teaching_backups')->insertGetId([
        'school_id' => $this->school->id,
        'user_id' => $this->owner->id,
        'payload' => $this->legacy,
        'summary' => json_encode(['courses' => 1], JSON_THROW_ON_ERROR),
        'mail_status' => 'sent',
        'created_at' => '2026-01-01 14:00:00',
        'updated_at' => '2026-01-02 14:00:00',
    ]);
});

it('authenticates legacy payloads in the read-only inventory without exposing their contents', function () {
    $this->artisan('teaching:personal-backup-migrate-legacy', ['school' => $this->school->id, '--dry-run' => true])
        ->expectsOutputToContain('Prüflauf ohne Änderungen')
        ->expectsOutputToContain('Altformat authentifiziert und lesbar')
        ->doesntExpectOutputToContain('Synthetische Übung')
        ->assertSuccessful();

    expect(PersonalTeachingBackup::findOrFail($this->backupId)->getRawOriginal('payload'))->toBe($this->legacy);
});

it('blocks retirement until every stored backup in the school verifies with a dedicated key', function () {
    $args = ['school' => $this->school->id, '--check-legacy-key-retirement' => true];
    $other = School::factory()->create();
    DB::table('personal_teaching_backups')->insert([
        'school_id' => $other->id, 'user_id' => $this->owner->id, 'payload' => $this->legacy, 'summary' => '{}',
    ]);
    $this->artisan('teaching:personal-backup-migrate-legacy', $args)
        ->expectsOutputToContain('hängt vom Anwendungsschlüssel ab')
        ->expectsOutputToContain('0 von 1 gespeicherten Backups')
        ->assertFailed();
    expect(PersonalTeachingBackup::findOrFail($this->backupId)->getRawOriginal('payload'))->toBe($this->legacy);

    $this->artisan('teaching:personal-backup-migrate-legacy', ['school' => $this->school->id, '--id' => [$this->backupId], '--apply' => true])
        ->assertSuccessful();

    Crypt::shouldReceive('decryptString')->never();
    $this->artisan('teaching:personal-backup-migrate-legacy', $args)
        ->expectsOutputToContain('1 von 1 gespeicherten Backups')
        ->expectsOutputToContain('Separat gespeicherte Dateien und andere Schulen müssen zusätzlich geprüft werden.')
        ->assertSuccessful();
});

it('rejects a partial retirement report and fails on unavailable dedicated keys', function () {
    $args = ['school' => $this->school->id, '--check-legacy-key-retirement' => true];
    $this->artisan('teaching:personal-backup-migrate-legacy', $args + ['--id' => [$this->backupId]])->assertExitCode(2);
    $this->artisan('teaching:personal-backup-migrate-legacy', ['school' => $this->school->id, '--id' => [$this->backupId], '--apply' => true])
        ->assertSuccessful();
    $stored = PersonalTeachingBackup::findOrFail($this->backupId)->getRawOriginal('payload');
    config(['personal_teaching_backups.keys' => '{}']);

    $this->artisan('teaching:personal-backup-migrate-legacy', $args)
        ->expectsOutputToContain('Ein eigener Backupschlüssel fehlt oder ist nicht getrennt.')
        ->expectsOutputToContain('0 von 1 gespeicherten Backups')
        ->assertFailed();
    expect(PersonalTeachingBackup::findOrFail($this->backupId)->getRawOriginal('payload'))->toBe($stored);
});

it('blocks retirement if a persisted backup key still shares application key material', function () {
    $args = ['school' => $this->school->id];
    $this->artisan('teaching:personal-backup-migrate-legacy', $args + ['--id' => [$this->backupId], '--apply' => true])
        ->assertSuccessful();
    $ring = json_decode(config('personal_teaching_backups.keys'), true, flags: JSON_THROW_ON_ERROR);
    config(['app.previous_keys' => ['base64:'.$ring['current-personal-key']]]);

    $this->artisan('teaching:personal-backup-migrate-legacy', $args + ['--check-legacy-key-retirement' => true])
        ->expectsOutputToContain('0 von 1 gespeicherten Backups')
        ->assertFailed();
    expect(PersonalTeachingBackup::findOrFail($this->backupId)->payload)->toBe($this->payload);
});

it('rekeys only explicitly selected backups without changing their metadata', function () {
    $unselected = DB::table('personal_teaching_backups')->insertGetId([
        'school_id' => $this->school->id, 'user_id' => $this->owner->id, 'payload' => $this->legacy, 'summary' => '{}',
    ]);
    $args = ['school' => $this->school->id, '--id' => [$this->backupId], '--apply' => true];
    $this->artisan('teaching:personal-backup-migrate-legacy', $args)
        ->expectsOutputToContain('umgestellt und erneut aus der Datenbank geprüft')
        ->assertSuccessful();

    $stored = PersonalTeachingBackup::findOrFail($this->backupId);
    $ciphertext = $stored->getRawOriginal('payload');
    expect($ciphertext)->toStartWith(PersonalTeachingBackupEncryption::PREFIX.'1:record:current-personal-key:')
        ->and($stored->payload)->toBe($this->payload)
        ->and($stored->getRawOriginal('updated_at'))->toBe('2026-01-02 14:00:00')
        ->and($stored->mail_status)->toBe('sent')
        ->and(PersonalTeachingBackup::findOrFail($unselected)->getRawOriginal('payload'))->toBe($this->legacy);

    $this->artisan('teaching:personal-backup-migrate-legacy', $args)
        ->expectsOutputToContain('bereits mit eigenem Schlüssel geschützt')
        ->assertSuccessful();
    expect($stored->fresh()->getRawOriginal('payload'))->toBe($ciphertext);
});

it('refuses writes without an exact matching selection in the local school', function () {
    $other = School::factory()->create();
    $this->artisan('teaching:personal-backup-migrate-legacy', ['school' => $this->school->id, '--apply' => true])->assertExitCode(2);
    $this->artisan('teaching:personal-backup-migrate-legacy', [
        'school' => $other->id, '--id' => [$this->backupId], '--apply' => true,
    ])->assertFailed();
    expect(PersonalTeachingBackup::findOrFail($this->backupId)->getRawOriginal('payload'))->toBe($this->legacy);
});

it('leaves ciphertext in place when legacy decryption or owner matching fails', function (bool $validCiphertext) {
    $ciphertext = $validCiphertext
        ? Crypt::encryptString(json_encode(array_replace($this->payload, ['user_id' => $this->owner->id + 1]), JSON_THROW_ON_ERROR))
        : 'truncated-test-fixture';
    DB::table('personal_teaching_backups')->where('id', $this->backupId)->update(['payload' => $ciphertext]);

    $this->artisan('teaching:personal-backup-migrate-legacy', [
        'school' => $this->school->id, '--id' => [$this->backupId], '--apply' => true,
    ])->expectsOutputToContain('Prüfung fehlgeschlagen, unverändert')->assertFailed();

    expect(PersonalTeachingBackup::findOrFail($this->backupId)->getRawOriginal('payload'))->toBe($ciphertext);
})->with(['invalid ciphertext' => [false], 'wrong owner' => [true]]);

it('rolls back the replacement when the database readback differs after writing', function () {
    $changedDuringWrite = false;
    DB::listen(function (QueryExecuted $query) use (&$changedDuringWrite): void {
        if ($changedDuringWrite || ! str_starts_with($query->sql, 'update `personal_teaching_backups` set `payload`')) {
            return;
        }
        $changedDuringWrite = true;
        DB::table('personal_teaching_backups')->where('id', $this->backupId)->update(['payload' => 'simulated-truncation']);
    });

    $this->artisan('teaching:personal-backup-migrate-legacy', [
        'school' => $this->school->id, '--id' => [$this->backupId], '--apply' => true,
    ])->expectsOutputToContain('Prüfung fehlgeschlagen, unverändert')->assertFailed();
    expect($changedDuringWrite)->toBeTrue()
        ->and(PersonalTeachingBackup::findOrFail($this->backupId)->getRawOriginal('payload'))->toBe($this->legacy);
});
