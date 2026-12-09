---
paths:
  - '{app/Http/Controllers/Admin/AdminController.php,app/Services/AdminService.php,tests/Feature/AdminControllerTest.php,tests/Unit/AdminServiceTest.php}'
---

# Unit

## Verify the admin account's own password and MFA
Admin password login verifies the selected account's own password and completes the MFA flow configured for that account. Keep submitted credentials out of login responses.

## Require active users throughout admin login
Only active users may enter the admin login flow. Filter inactive accounts from the email/school selection and revalidate active/confirmed state in the central login completion method so password, legacy 2FA, and authenticator paths cannot bypass the rule.
