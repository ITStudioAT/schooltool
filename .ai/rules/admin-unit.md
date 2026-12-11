---
paths:
  - '{app/Jobs/ImportTeachersListJob.php,app/Http/Controllers/Admin/TeachersListController.php,tests/{Unit/ImportTeachersListJobTest.php,Feature/TeachersListControllerTest.php}}'
---

# Admin Unit

## Preview school-scoped teacher-list imports before applying
Teacher-list imports use the school's scope and affect the emails in the file. Preview the existing accounts to activate, bind an expiring Authenticator confirmation to that plan, and recompute it under the school lock before applying. Audit status and role changes and revoke affected authentication material in the transaction. Preserve the status of omitted and protected accounts. Hide legacy allowlist rows that already have a same-school user.

## Scope teacher-import status to school and user
Persist teacher-list import progress in cache under both the current school ID and importing user ID. Mark it running only after the initial upload request succeeds and finished before broadcasting success or failure, so the authenticated polling endpoint cannot expose another school's or user's import state.

## Sort the imported teacher list by person name
Order the teaching settings teacher list by last name, then first name, then short code. The short code is displayed as secondary information and must not be the primary alphabetical sort key.
