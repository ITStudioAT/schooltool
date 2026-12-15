---
paths:
  - '{app/Services/AdminService.php,app/Http/Controllers/Admin/AdminController.php,resources/js/pages/admin/auth/UnknownPassword.vue}'
---

# Auth

## Authenticator requirements and Admin password login

New and existing accounts default to one-factor login. Only a personal, confirmed selection enables extra login factors. Preserve enrolled authenticators, shared factors, passkeys, recovery codes and verified second email addresses. Treat sign-in preference and enrollment for sensitive operations separately. Bind privileged browser sessions to the actual verified account and credentials. Retain the school-specific account and mailbox activation checks.

An existing profile password can change only after a recent browser-bound confirmation of the current password and the configured second factor. A session-bound email code can set the initial password for an eligible account without an existing password. Confirm SEPA mandate export with the current password and an authenticator code.

For passwordless specialist administrators, an eligible same-school administrator must authorize a short-lived first-password invitation with fresh MFA. Require the recipient to verify the existing mailbox. Consuming the invitation sets only the first password. The regular login then enforces the factors required for the account.

Pre-authentication school options come only from the public school directory and must be independent of the submitted email. The passwordless code request gives the same response for eligible and ineligible accounts. Support explicit school IDs for schools outside the directory.

## Passwordless login retains the required factors
Kennwort unbekannt is a passwordless admin login: after valid email codes, complete login without changing the password or requiring password entry. Preserve active/confirmed accounts, the admin login role whitelist, single-use expiring codes, legacy second-email verification, and confirmed authenticator/recovery-code challenges.
