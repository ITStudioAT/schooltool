<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Rules\NotCommonPassword;
use App\Rules\PasswordHashLength;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        Password::defaults(fn (): Password => Password::min(15)->rules([new PasswordHashLength, new NotCommonPassword]));

        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
    }
}
