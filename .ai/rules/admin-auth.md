---
paths:
  - '{resources/js/pages/admin/auth/Login.vue,resources/js/pages/admin/auth/UnknownPassword.vue}'
---

# Admin Auth

## Open admin immediately after successful code login
After confirmed email-code, authenticator, or recovery-code login, navigate directly with window.location.replace('/admin'). Do not await loadConfig or reuse SPA authentication state first: pending/failed guest config requests can stall navigation or redirect back to login and trigger logout. Pending factors and failed codes must stay on their forms.

## Use the regular login for Hopp account verification
HTTP 202 from a Hopp link or switch resumes the normal login in a new document. Keep only the selected account's email and school in a one-use, short-lived session-storage hint. The login form still collects credentials and factors normally. Preserve pending server verification when a guest opens the passwordless form. Report a saved link or quick switch only after its successful HTTP 200 or 204 response.
