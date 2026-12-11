---
paths:
  - '{app/Jobs/Teaching/Import116Job.php,app/Http/Controllers/Admin/Teaching/FileUploadController.php}'
---

# Admin Teaching

## Reject partial Import 116 data before mutation
Stage and semantically validate the whole Import 116 workbook before mutating active data. Missing required headers, any non-empty row missing Klasse/Schülerkennzahl/Familienname/Vorname, or any invalid Test-V3 school level on the students-timetables upload must fail the entire import and preserve the prior dataset; error messages must identify missing fields or sample Excel rows.

## Import 116 school-level issues are non-blocking warnings
Supersedes 'Reject partial Import 116 data before mutation' for school-level plausibility issues: import structurally complete student rows with their original school levels even when Tests V3 flags them. Persist warning_rows and sample Excel-row warnings in the run report and expose them in the UI. Missing required headers/identity fields and files without importable student records still fail before active-data mutation. Import 116 is incremental and updates only the students in the file.

## Bind Import 116 uploads to their source and school year
Bind upload initiation, continuation and resume to the uploader, school, personal school year and upload ID. Archive the validated XLSX directly under its unique ID in the school's private year directory and verify its SHA-256 before processing. Temporary upload receipts may expire independently of archived sources.
