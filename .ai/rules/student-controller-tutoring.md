---
paths:
  - '{app/Services/{AdminService,StudentService,RestaurantHomepageAuthService}.php,app/Http/Controllers/{Homepage/HomepageController,Student/StudentController}.php}'
---

# Public Password Login

## Verify the target account's password in public login
Public homepage, student and restaurant password logins verify only the selected account's own password. Preserve account eligibility and the existing public-login 2FA restrictions. Match the email and school to the selected account. Keep submitted credentials out of login responses.
