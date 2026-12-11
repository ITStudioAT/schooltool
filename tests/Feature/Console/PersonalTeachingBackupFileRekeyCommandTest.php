<?php

use App\Services\PersonalTeachingBackupEncryption;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->workspace = sys_get_temp_dir().DIRECTORY_SEPARATOR.'schooltool-file-rekey-'.Str::uuid();
    mkdir($this->workspace, 0700);
    $this->source = $this->workspace.DIRECTORY_SEPARATOR.'source.schooltool';
    $this->destination = $this->workspace.DIRECTORY_SEPARATOR.'protected.schooltool';
    $this->envelope = [
        'format' => 'personal-teaching-backup',
        'created_at' => '2026-01-02T03:04:05.000000Z',
        'payload' => ['version' => 1, 'school_id' => 17, 'user_id' => 42, 'tables' => [], 'settings' => [], 'files' => []],
        'summary' => ['title' => 'synthetic-only fixture'],
    ];
    $this->oldKey = random_bytes(32);
    $this->legacy = (new Encrypter($this->oldKey, 'AES-256-CBC'))->encryptString(json_encode($this->envelope, JSON_THROW_ON_ERROR));
    file_put_contents($this->source, $this->legacy);
    config([
        'personal_teaching_backups.active_key' => 'portable-test',
        'personal_teaching_backups.keys' => json_encode(['portable-test' => base64_encode(random_bytes(32))], JSON_THROW_ON_ERROR),
    ]);
    $this->args = ['school' => 17, 'user' => 42, 'file' => $this->source];
});

afterEach(function () {
    foreach ([$this->source, $this->destination] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    rmdir($this->workspace);
});

it('rekeys one offline file and verifies that the replacement can be opened without the application key', function () {
    $enteredKey = 'base64:'.base64_encode($this->oldKey);
    $this->artisan('teaching:personal-backup-rekey-file', $this->args + ['--output' => $this->destination, '--prompt-old-key' => true])
        ->expectsQuestion('Historischen Anwendungsschlüssel verdeckt eingeben', $enteredKey)
        ->doesntExpectOutputToContain($enteredKey)
        ->doesntExpectOutputToContain('synthetic-only fixture')
        ->assertSuccessful();

    $new = file_get_contents($this->destination);
    expect(file_get_contents($this->source))->toBe($this->legacy)
        ->and($new)->toStartWith(PersonalTeachingBackupEncryption::PREFIX.'1:file:portable-test:');

    Crypt::shouldReceive('decryptString')->never();
    $this->artisan('teaching:personal-backup-rekey-file', array_replace($this->args, [
        'file' => $this->destination, '--verify-only' => true,
    ]))->expectsOutputToContain('unabhängig vom Anwendungsschlüssel geprüft')->assertSuccessful();
    $this->artisan('teaching:personal-backup-rekey-file', $this->args + ['--verify-only' => true])->assertFailed();
    expect(app(PersonalTeachingBackupEncryption::class)->decrypt($new, PersonalTeachingBackupEncryption::FILE, true))
        ->toBe($this->envelope);
});

it('rejects a wrong key, wrong scope or reuse of the historical key as the destination key', function (string $mode) {
    $args = $this->args;
    if ($mode === 'wrong school') {
        $args['school']++;
    }
    if ($mode === 'wrong user') {
        $args['user']++;
    }
    if ($mode === 'shared key') {
        config(['personal_teaching_backups.keys' => json_encode(['portable-test' => base64_encode($this->oldKey)], JSON_THROW_ON_ERROR)]);
    }
    $enteredKey = 'base64:'.base64_encode($mode === 'wrong key' ? random_bytes(32) : $this->oldKey);
    $this->artisan('teaching:personal-backup-rekey-file', $args + ['--output' => $this->destination, '--prompt-old-key' => true])
        ->expectsQuestion('Historischen Anwendungsschlüssel verdeckt eingeben', $enteredKey)
        ->doesntExpectOutputToContain($enteredKey)
        ->assertFailed();
    expect(file_exists($this->destination))->toBeFalse()
        ->and(file_get_contents($this->source))->toBe($this->legacy);
})->with(['wrong key', 'wrong school', 'wrong user', 'shared key']);

it('never overwrites an existing destination, including the original file', function () {
    Crypt::swap(new Encrypter($this->oldKey, 'AES-256-CBC'));
    file_put_contents($this->destination, 'preserved synthetic destination');

    $this->artisan('teaching:personal-backup-rekey-file', $this->args + ['--output' => $this->destination])->assertFailed();
    $this->artisan('teaching:personal-backup-rekey-file', $this->args + ['--output' => $this->source])->assertFailed();

    expect(file_get_contents($this->source))->toBe($this->legacy)
        ->and(file_get_contents($this->destination))->toBe('preserved synthetic destination');
});
