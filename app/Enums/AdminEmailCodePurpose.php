<?php

namespace App\Enums;

enum AdminEmailCodePurpose: string
{
    case Registration = 'registration';
    case PasswordLogin = 'password-login';
    case AuthenticatorEnrollment = 'authenticator-enrollment';
    case SpecialistAdminSetup = 'specialist-admin-setup';
    case TeacherEnrollment = 'teacher-enrollment';
    case HomepageLogin = 'homepage-login';
    case TeachingStudentLogin = 'teaching-student-login';
    case TimetableStudentLogin = 'timetable-student-login';
    case RestaurantLogin = 'restaurant-login';
    case RestaurantPasswordLogin = 'restaurant-password-login';
    case RestaurantAuthenticatorEnrollment = 'restaurant-authenticator-enrollment';
    case RestaurantRegistration = 'restaurant-registration';
    case RestaurantSepaReceipt = 'restaurant-sepa-receipt';
    case SchoolRegistration = 'school-registration';
    case SchoolRegistrationLogin = 'school-registration-login';
    case EmailLogin = 'email-login';
    case EmailLoginSecondFactor = 'email-login-second-factor';
    case ProfileEmail = 'profile-email';
    case ProfilePassword = 'profile-password';
    case ProfilePasswordChange = 'profile-password-change';
    case StudentPasswordChange = 'student-password-change';
    case RestaurantPasswordChange = 'restaurant-password-change';
    case ProfileTwoFactorEmail = 'profile-two-factor-email';
    case ProfileSecurityConfirmation = 'profile-security-confirmation';
    case PasswordThrottleRecovery = 'password-throttle-recovery';
}
