<?php

use App\Models\User;
use App\Services\HopperAuthentication;

function linkVerifiedHopperAccountsForTests(User $source, User ...$targets): void
{
    foreach ($targets as $target) {
        app(HopperAuthentication::class)->rememberVerifiedLink($source->refresh(), $target->refresh());
    }
}

function linkSameEmailHopperAccountsForTests(User $source, User ...$targets): void
{
    $source->forceFill(['email_verified_at' => now()])->save();

    foreach ($targets as $target) {
        $target->forceFill([
            'email' => $source->email,
            'email_verified_at' => now(),
        ])->save();
    }

    linkVerifiedHopperAccountsForTests($source, ...$targets);
}
