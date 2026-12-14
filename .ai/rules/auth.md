---
paths:
  - '{app/Services/AdminService.php,app/Http/Controllers/Admin/AdminController.php,resources/js/pages/admin/auth/UnknownPassword.vue}'
---

# Auth

## Authenticator requirements and Admin password login

The admin, super_admin, teacher, teaching_admin, materials_admin, studentstimetables_admin and studentstimetables_moderator roles require an authenticator or single-use recovery code in the current browser session. First-time enrollment requires the current password and the existing verified mailbox, followed by confirmation of the authenticator. Legacy email-only login, remember cookies and account switching cannot establish privileged access.

The regular Admin password entry point also accepts register_admin and lunch_admin without an authenticator when the account has no other authenticator-required role and no confirmed authenticator. Preserve any configured email second factor. Bind this login to its own browser proof and keep fresh authenticator checks for sensitive actions and other login paths.

The temporary `SCHOOLTOOL_TEMPORARY_ADMIN_PASSWORD_LOGIN` option also allows admin, super_admin, teaching_admin, materials_admin and studentstimetables_admin on this same password entry point. The production installation at `https://schooltool.at` enables the option by default for this release. Set the option to `false` and rebuild Laravel's config cache to withdraw the temporary fallback and expire its sessions. Teacher and studentstimetables_moderator still require their authenticator, including on accounts with an additional admin role. Preserve configured authenticators, passkeys and email factors. Invalidate the restricted password proof when the account roles change.

An existing profile password can change only after a recent browser-bound confirmation of the current password and the configured second factor. A session-bound email code can set the initial password for an eligible account without an existing password. Confirm SEPA mandate export with the current password and an authenticator code.

For passwordless specialist administrators, an eligible same-school administrator must authorize a short-lived first-password invitation with fresh MFA. Require the recipient to verify the existing mailbox. Consuming the invitation sets only the first password. The regular login then enforces the factors required for the account.

Pre-authentication school options come only from the public school directory and must be independent of the submitted email. The passwordless code request gives the same response for eligible and ineligible accounts. Support explicit school IDs for schools outside the directory.

## Passwordless login retains the required factors
Kennwort unbekannt is a passwordless admin login: after valid email codes, complete login without changing the password or requiring password entry. Preserve active/confirmed accounts, the admin login role whitelist, single-use expiring codes, legacy second-email verification, and confirmed authenticator/recovery-code challenges.
