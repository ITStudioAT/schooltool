---
paths:
  - app/Http/Controllers/Admin/Teaching/FileUploadController.php
  - app/Http/Controllers/Admin/Teaching/TeachingBackupController.php
---

# Controllers Admin Teaching

## Keep Import116 XLSX-only
Import116 accepts XLSX only because the installed OpenSpout/SimpleExcel reader cannot parse legacy XLS reliably. Import166 retains its existing XLS support; do not broaden Import116 validation without adding a proven legacy reader.

## Stream teaching backup downloads without fpassthru
Cloudways disables fpassthru(), so Storage::download() fails while transmitting teaching backups. Use readStream() and bounded fread() chunks in streamDownload(), closing in finally. Preserve school/year authorization, ASCII filenames, Content-Length, ZIP/JSON content types and private/no-store headers. Verify actual streamed bytes with php -d disable_functions=fpassthru vendor/pestphp/pest/bin/pest --compact tests/Unit/TeachingBackupDownloadTest.php; these tests require no database mutations.

School-wide backup downloads require browser-bound confirmation of the current password and authenticator for teaching-backup-export. Perform the role and school/year checks before reading the backup or opening its stream. Keep browser downloads streamed so large backup files do not build a JavaScript blob in memory.

School-wide deletion and full restore use separate permissions and consume distinct five-minute authenticator proofs scoped to the backup ID. Teaching admins need the respective explicit permission. Personal backup export checks ownership, the current password and any configured second factor in the browser, with proof scoped to the same backup ID.

Partial and OVH recovery use the school restore permission and their own single-use confirmations. Partial approval includes the validated selection and overwrite flag. OVH approval includes the missing-files-only intent. Workers recheck restore permission and scope. Personal restore requires a separate owner-bound confirmation, including after an encrypted file is imported.
