---
paths:
  - app/Services/AbaLocalDocumentTextExtractor.php
  - 'app/Services/PersonalTeachingBackup*.php'
  - 'app/Services/TeachingBackupArchive*.php'
  - 'app/Services/TeachingBackup*.php'
  - app/Services/TeachingCourseService.php
  - app/Services/EncryptedRecordArchive.php
  - '{app/Services/UserHopperService.php,app/Services/HopperAuthentication.php,app/Services/Teaching/TeachingToolsSchoolScope.php,app/Services/MaterialsV2/MaterialV2ReadScope.php,app/Services/Materials/MaterialService.php,app/Services/OvhStorageExplorer.php}'
---

# Services

## Do not install document extractors at runtime
Mammoth is optional and may be invoked only when already installed. Never call npx --yes or another runtime network installer for an uploaded document; keep the local XML/PhpWord fallbacks deterministic.

## Keep personal teaching recovery isolated from school backups
Personal teaching snapshots span all schoolyears of one owner/current school and must never call school-wide TeachingBackupService restoration. Preserve the complete course graph, including orphan children left by legacy course deletion, and reject foreign incoming references before rebuilding with stable IDs. Shared student accounts remain unchanged; missing identities require administrator-approved remapping. New database and download envelopes use separate authenticated domains and the dedicated `PERSONAL_TEACHING_BACKUP_KEYS` ring. Retain the prior key IDs for recovery after rotation. Only legacy database rows and files use the application key for reading.

Before retiring prior application encryption keys, check each school's stored personal backups with `teaching:personal-backup-migrate-legacy <school> --check-legacy-key-retirement`. The check reads every retained database backup with the dedicated ring. Account owners must recover and re-export their separately held legacy files while the old key is still available.

Administrator approval of personal backup mappings consumes an authenticator proof bound to the backup and the complete proposed mapping. Save encrypted before/after identifiers in the security audit in the same transaction. The owner reviews the mappings before confirmation. Recheck the reviewed digest under the same owner/backup locks that protect restoration from concurrent edits.

Automatic delivery of private personal backups requires an address-bound mailbox proof. Populate that proof only after a successful mailbox challenge. Preserve legacy E-Mail verification dates for existing display and login flows, and clear the delivery proof when the mailbox identity or verification status changes.

Portable personal backups use only dedicated keys at the web import boundary. Re-encrypt old portable files on a local console for the exact embedded school and account. A historical application key may be entered through a hidden prompt and must differ from the replacement key. Verify the encrypted copy before publishing it, and retain the original unless the operator later makes an explicit retention decision.

## Keep teaching archives compatible with disabled tmpfile
Cloudways production disables tmpfile(), causing school teaching backup creation and attachment restoration to fail. Use tempnam() plus fopen() for disk-backed streams; register paths before opening and close/unlink them in finally. Keep writer temporary paths until ZIP finalization. TeachingBackupArchiveTest runs archive round-trip and failure cleanup in a child PHP process with disable_functions=tmpfile because PHPUnit itself needs tmpfile().

## Keep school backup entry settings as a complete graph
School archive v3 includes teaching_entry_areas, teaching_entry_grading_parts and teaching_entry_definitions. Remap their owner and foreign IDs before inserting courses; partial restores clone settings to preserve other courses. Continue reading v1/v2, but reject archives whose courses reference omitted entry areas before queueing or creating safety backups. Refresh preview validation from archive contents, never trust cached summary validation.

A full school restore reconciles course ownership and classroom data. Keep existing accounts' live roles and active schoolyear. Only remap the active Import 116 link for accounts in the restored schoolyear. Create placeholder accounts without roles and keep them inactive. Assign account roles only through authorized user administration.

New school archives use a Sodium secretstream envelope around the validated archive and an independent Ed25519 signature. Require `TEACHING_BACKUP_ACTIVE_KEY`, `TEACHING_BACKUP_KEYS`, `TEACHING_BACKUP_SIGNING_KEY_ID`, `TEACHING_BACKUP_SIGNING_SEED` and `TEACHING_BACKUP_VERIFICATION_KEYS` in production. The encryption key ring is a JSON object of Base64-encoded random 32-byte keys. Use an independently generated Base64-encoded 32-byte signing seed and a JSON ring of its corresponding and earlier Base64-encoded Ed25519 public keys. Retain old decryption keys and public verification keys before rotating. Domain-separated keys derived from `APP_KEY` are a local/testing convenience. New imports of unsigned files require admin confirmation for the actual uploaded SHA-256 and remain labeled as legacy after encryption and signing. Full and partial restores of legacy archives require independent original provenance in addition to the one-use confirmation of the exact stored file. The independently signed reference applies to the original bytes inside a later Schooltool envelope. The application records the reference and stored fingerprint with the restore and checks both again in the worker. Preview and download remain available for unknown archives. The missing-only OVH recovery authenticates each recovered file against its existing submission receipt.

## Register independently retained school archive evidence

Use the SHA-256 from the original trusted copy or a separately retained, authoritative backup inventory. A hash computed from the untrusted restore candidate cannot establish its provenance. The archive custodian signs the reference offline with an independent Ed25519 key. Keep this private key outside Schooltool and outside the school archive sealing keyring. Existing Schooltool verification keys cannot also approve legacy provenance.

An infrastructure operator loads the custodian's Base64 Ed25519 public key into `TEACHING_BACKUP_LEGACY_PROVENANCE_KEYS`, a JSON object keyed by `key_id`. Load the signed references into `TEACHING_BACKUP_LEGACY_PROVENANCE_REFERENCES` as a JSON list. Each reference contains `key_id`, `evidence_id`, integer `school_id` and `schoolyear_id`, lowercase hexadecimal `sha256` of the original archive bytes, and the Base64 detached `signature`. Use identifiers containing letters, digits, dots, underscores or hyphens, beginning with a letter or digit and with a maximum length of 64. `evidence_id` identifies the retained inventory record.

Sign the UTF-8 bytes of the following six lines joined by LF without a final newline.

```text
schooltool/teaching-backup/legacy-provenance/v1
<key_id>
<evidence_id>
<school_id as decimal integer>
<schoolyear_id as decimal integer>
<lowercase SHA-256 of the original archive>
```

Empty lists keep destructive legacy restore blocked. Remove compromised keys or revoked references from configuration and refresh application and worker configuration before resuming restoration.

## Synchronize course student rows once across identity aliases
A TeachingCourseStudent may have user, Import116 and linked-import-user identity keys. Process each stored row once, match all aliases before choosing active/deleted/omitted state, give active selection priority and consume all matched aliases. Looping mutations over the alias map can immediately soft-delete a row just updated or restored. Preserve removal protection across every alias.

## Remap saved work recipients during personal recovery
Administrator-approved student account remapping must also update user student_id references in work status.evaluation_pdfs, dispatch_notifications and dispatch_attempts, preserving null overall-PDF recipients. These keys contain registered user IDs; use the users mapping, not the mixed user/import116 course mapping. Preserve dispatch purpose, timestamps and restored private file bytes.

## Use verified Hopp pairs for cross-account data
Display Hopp targets and allow switching only for a durable credential-bound pair with active confirmed accounts and reciprocal bookmarks. Start enrollment from the requester-supplied email and school. Use the same public school directory as the admin login and avoid looking up a user before returning the pending login response. Cross-account content still requires independent module role, licence and MFA checks and explicit sharing. OVH personal roots also require the same verified email on both accounts.

Create a Hopp pairing only after the normal login flow verifies both accounts in the initiating browser. A protected target also needs a direct proof from the last two minutes for that exact account before a fast switch. Preserve its original proof time and recheck the durable link while a fast-switched session stays active.
