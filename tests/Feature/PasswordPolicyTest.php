<?php

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

test('new passwords must be long and absent from the local compromised password list', function (string $password, bool $valid): void {
    $result = Validator::make(['password' => $password], ['password' => ['required', Password::default()]]);

    expect($result->passes())->toBe($valid);
})->with([
    'legacy length is no longer accepted for a new password' => ['short-example', false],
    'a breached password meeting the length requirement is rejected' => ['123456789012345', false],
    'an independent passphrase meets the policy' => ['PaperWindow-Lake-sample-639', true],
]);
