<?php

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

test('new passwords must be long and absent from the local compromised password list', function (string $password, bool $valid): void {
    $result = Validator::make(['password' => $password], ['password' => ['required', Password::default()]]);

    expect($result->passes())->toBe($valid);
})->with([
    'seven characters are too short' => ['E7!hR3?', false],
    'eight characters meet the length requirement' => ['E7!hR3?w', true],
    'a breached eight-character password is rejected' => ['12345678', false],
    'a longer breached password is rejected' => ['123456789012345', false],
    'an independent passphrase meets the policy' => ['PaperWindow-Lake-sample-639', true],
]);

test('new passwords respect the byte length of the configured hasher', function (string $driver, string $password, bool $valid): void {
    config(['hashing.driver' => $driver]);

    $result = Validator::make(['password' => $password], ['password' => ['required', Password::default()]]);

    expect($result->passes())->toBe($valid);
})->with([
    'bcrypt on the ASCII limit' => ['bcrypt', str_repeat('az', 36), true],
    'bcrypt above the ASCII limit' => ['bcrypt', str_repeat('az', 36).'x', false],
    'bcrypt on the UTF-8 limit' => ['bcrypt', str_repeat('ä', 36), true],
    'bcrypt above the UTF-8 limit' => ['bcrypt', str_repeat('ä', 36).'x', false],
    'argon2id above the bcrypt limit' => ['argon2id', str_repeat('ä', 40), true],
]);
