---
paths:
  - '{app/Services/AdminService.php,app/Services/StudentsTimetablesStudentService.php}'
  - '{app/Services/PersonalTeachingBackupService.php,app/Services/TeachingBackupService.php}'
---

# Services Services

## Use account-specific credentials in all environments
Verify the selected account's own password in Admin, homepage, teaching, SEPP and restaurant login. Administrative account takeover uses the separate marked flow with a fresh actor login proof (ten minutes), a separate takeover expiry and an audit record. Use the actor's chosen login factors. Leaving an impersonation must preserve the original confirmation timestamp. Test both boundaries using isolated databases.

## Keep copied preview unit files private in teaching backups
For curriculum unit_file rows whose stored disk is exactly s3, reuse CurriculumUnitFileService::diskName when collecting backup sources. A preview local result must read only its private copy; never fall back to public/default/S3 if that copy is missing or unreadable. Preserve table metadata and main, null/empty, whitespace, unknown-disk and upload fallback behavior. Keep the global preview remote-storage block unchanged.
