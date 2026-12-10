---
paths:
  - '{app/Http/Controllers/Admin/{UserController.php,UserWithRoleController.php,SpaRoleController.php,StudentsTimetables/AdminUserController.php,StudentsTimetables/TeacherAccountController.php},resources/js/pages/admin/superAdmin/components/Users.vue,tests/**}'
---

# Pages Admin Super Admin Components

## Never deactivate super admins
A user with the super_admin role must never transition from active to inactive through any admin or Students Timetables account endpoint. Reject deactivation server-side and hide the lock action in the UI. If legacy data contains an inactive super_admin, allow reactivation.

## Confirm account approvals and role catalog changes

Administrative account approvals bind the selected IDs, requested action and justification to the one-use security confirmation. Staff may request a verification link, while the email address is verified by its owner. Protect system role names and bind custom role catalog mutations to the reviewed values or selection. Record each effective change in the encrypted audit within the same transaction.
