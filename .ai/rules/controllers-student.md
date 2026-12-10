---
paths:
  - '{app/Http/Controllers/Student/StudentController.php,app/Services/StudentService.php,app/Http/Controllers/Admin/UserController.php,tests/Feature/Controllers/Student/StudentControllerTest.php}'
---

# Controllers Student

## Preserve student roles when blocking imported students
Unterricht login may identify a candidate from Import116 for the requested school and its active schoolyear. Create or update the linked account, activate a placeholder and assign student only after verifying the candidate's password or the session-bound, single-use code. Existing inactive student accounts and explicitly suspended accounts remain blocked, including accounts linked by import after an email change.

Administrative creation with roles, login-email changes and role changes require one-use browser confirmation with password and authenticator. The encrypted before/after record must be saved in the same transaction. Revoke existing sessions and personal access tokens when administrative changes alter the login email or roles.
