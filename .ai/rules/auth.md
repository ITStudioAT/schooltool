---
paths:
  - '{app/Services/AdminService.php,app/Http/Controllers/Admin/AdminController.php,resources/js/pages/admin/auth/UnknownPassword.vue}'
---

# Auth

## Privileged accounts require a confirmed authenticator

The admin and super_admin roles require an authenticator or single-use recovery code in the current browser session. First-time enrollment requires the current password and the existing verified mailbox, followed by confirmation of the authenticator. Legacy email-only login, remember cookies and account switching cannot establish privileged access.

## Passwordless login retains the required factors
Kennwort unbekannt is a passwordless admin login: after valid email codes, complete login without changing the password or requiring password entry. Preserve active/confirmed accounts, the admin login role whitelist, single-use expiring codes, legacy second-email verification, and confirmed authenticator/recovery-code challenges.
