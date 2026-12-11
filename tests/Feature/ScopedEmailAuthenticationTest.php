<?php

use App\Enums\AdminEmailCodePurpose;
use App\Models\User;
use App\Services\AdminEmailCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('binds a one-time email code to the account, purpose and browser session', function () {
    $user = User::factory()->create(['email' => 'code-scope@example.test']);
    $codes = app(AdminEmailCodes::class);
    $teaching = AdminEmailCodePurpose::TeachingStudentLogin;
    $code = $codes->issue($user, $teaching, $user->email, 'browser-one');

    expect($user->fresh()->token_2fa)->toBeNull()
        ->and($codes->verify($user, AdminEmailCodePurpose::TimetableStudentLogin, $user->email, $code, 'browser-one'))->toBeFalse()
        ->and($codes->verify($user, $teaching, $user->email, $code, 'browser-two'))->toBeFalse()
        ->and($codes->verify($user, $teaching, $user->email, $code, 'browser-one'))->toBeTrue()
        ->and($codes->verify($user, $teaching, $user->email, $code, 'browser-one'))->toBeFalse();
});

it('keeps codes for two browsers valid independently', function () {
    $user = User::factory()->create(['email' => 'parallel@example.test']);
    $codes = app(AdminEmailCodes::class);
    $purpose = AdminEmailCodePurpose::TeachingStudentLogin;
    $first = $codes->issue($user, $purpose, $user->email, 'browser-one');
    $second = $codes->issue($user, $purpose, $user->email, 'browser-two');

    expect($codes->verify($user, $purpose, $user->email, $first, 'browser-one'))->toBeTrue()
        ->and($codes->verify($user, $purpose, $user->email, $first, 'browser-one'))->toBeFalse()
        ->and($codes->verify($user, $purpose, $user->email, $second, 'browser-two'))->toBeTrue();
});
