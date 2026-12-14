---
paths:
  - '{app/Services/AdminService.php,app/Http/Controllers/Admin/AdminController.php,resources/js/pages/admin/auth/UnknownPassword.vue}'
---

# Auth

## Privileged accounts require a confirmed authenticator

The admin, super_admin, teacher, teaching_admin, materials_admin, studentstimetables_admin and studentstimetables_moderator roles require an authenticator or single-use recovery code in the current browser session. First-time enrollment requires the current password and the existing verified mailbox, followed by confirmation of the authenticator. Legacy email-only login, remember cookies and account switching cannot establish privileged access.

The regular Admin password entry point also accepts register_admin and lunch_admin without an authenticator when the account has no other authenticator-required role and no confirmed authenticator. Preserve any configured email second factor. Bind this login to its own browser proof and keep fresh authenticator checks for sensitive actions and other login paths.

An existing profile password can change only after a recent browser-bound confirmation of the current password and the configured second factor. A session-bound email code can set the initial password for an eligible account without an existing password. Confirm SEPA mandate export with the current password and an authenticator code.

For passwordless specialist administrators, an eligible same-school administrator must authorize a short-lived first-password invitation with fresh MFA. Require the recipient to verify the existing mailbox. Consuming the invitation sets only the first password. The regular login then enforces the factors required for the account.

Pre-authentication school options come only from the public school directory and must be independent of the submitted email. The passwordless code request gives the same response for eligible and ineligible accounts. Support explicit school IDs for schools outside the directory.

## Passwordless login retains the required factors
Kennwort unbekannt is a passwordless admin login: after valid email codes, complete login without changing the password or requiring password entry. Preserve active/confirmed accounts, the admin login role whitelist, single-use expiring codes, legacy second-email verification, and confirmed authenticator/recovery-code challenges.
