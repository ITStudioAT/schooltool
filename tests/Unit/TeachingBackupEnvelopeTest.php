<?php

use App\Services\TeachingBackupEnvelope;
use App\Services\TeachingBackupTemporaryFile;
use Tests\TestCase;

uses(TestCase::class);

test('school backup envelopes authenticate encrypted content, provenance and the final record', function () {
    $envelope = app(TeachingBackupEnvelope::class);
    $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
    $public = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)));
    config([
        'teaching_backups.active_key' => 'first',
        'teaching_backups.keys' => ['first' => base64_encode(random_bytes(32))],
        'teaching_backups.signing_key_id' => 'signer-1',
        'teaching_backups.signing_seed' => base64_encode($seed),
        'teaching_backups.verification_keys' => ['signer-1' => $public],
    ]);
    $file = new TeachingBackupTemporaryFile;
    $plaintext = str_repeat('Synthetic school backup data ', 100_000);
    file_put_contents($file->path, $plaintext);

    $sealed = $envelope->seal($file->path, legacy: true);
    $encrypted = file_get_contents($sealed['file']->path);
    expect($encrypted)->not->toContain('Synthetic school backup data')
        ->and($sealed['integrity'])->toBe(['sha256' => hash('sha256', $plaintext), 'origin' => 'legacy', 'key_id' => 'first', 'signing_key_id' => 'signer-1']);
    $keys = config('teaching_backups.keys');
    config(['teaching_backups.active_key' => 'second', 'teaching_backups.keys' => [...$keys, 'second' => base64_encode(random_bytes(32))]]);
    $opened = $envelope->open($sealed['file']->path);
    expect(file_get_contents($opened['file']->path))->toBe($plaintext)->and($opened['integrity'])->toBe($sealed['integrity']);

    foreach ([substr($encrypted, 0, -1), $encrypted.'trailing', substr_replace($encrypted, 'S', 15, 1)] as $invalid) {
        file_put_contents($sealed['file']->path, $invalid);
        expect(fn () => $envelope->open($sealed['file']->path))->toThrow(JsonException::class);
    }

    file_put_contents($sealed['file']->path, $encrypted);
    config(['teaching_backups.keys' => [], 'teaching_backups.signing_seed' => null]);
    expect($envelope->verify($sealed['file']->path))->toBe(['origin' => 'legacy', 'key_id' => 'first', 'signing_key_id' => 'signer-1']);
    expect(fn () => $envelope->open($sealed['file']->path))->toThrow(JsonException::class);

    config(['teaching_backups.verification_keys' => ['signer-1' => base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()))]]);
    expect(fn () => $envelope->verify($sealed['file']->path))->toThrow(JsonException::class);
    config(['teaching_backups.verification_keys' => ['signer-1' => $public]]);
    file_put_contents($sealed['file']->path, substr_replace($encrypted, $encrypted[80] ^ "\x01", 80, 1));
    expect(fn () => $envelope->verify($sealed['file']->path))->toThrow(JsonException::class);
});

test('school backup encryption requires a dedicated key in production', function () {
    app()->detectEnvironment(fn () => 'production');
    config(['teaching_backups.active_key' => null, 'teaching_backups.keys' => '{}']);
    $file = new TeachingBackupTemporaryFile;
    file_put_contents($file->path, 'Synthetic archive');

    expect(fn () => app(TeachingBackupEnvelope::class)->seal($file->path))->toThrow(JsonException::class, 'Configure an active teaching backup encryption key.');
});
