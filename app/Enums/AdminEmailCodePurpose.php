<?php

namespace App\Enums;

enum AdminEmailCodePurpose: string
{
    case Registration = 'registration';
    case PasswordLogin = 'password-login';
    case EmailLogin = 'email-login';
    case EmailLoginSecondFactor = 'email-login-second-factor';
    case ProfileEmail = 'profile-email';
    case ProfilePassword = 'profile-password';
    case ProfileTwoFactorEmail = 'profile-two-factor-email';
    case ProfileSecurityConfirmation = 'profile-security-confirmation';
}
