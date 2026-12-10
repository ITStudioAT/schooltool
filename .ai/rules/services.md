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
Personal teaching snapshots span all schoolyears of one owner/current school and must never call school-wide TeachingBackupService restoration. Preserve the complete course graph, including orphan children left by legacy course deletion, and reject foreign incoming references before rebuilding with stable IDs. Shared student accounts remain unchanged; missing identities require administrator-approved remapping. Download/import envelopes are authenticated and encrypted with the installation key; never silently promise recovery without that key.

Administrator approval of personal backup mappings consumes an authenticator proof bound to the backup and the complete proposed mapping. Save encrypted before/after identifiers in the security audit in the same transaction. The owner reviews the mappings before confirmation. Recheck the reviewed digest under the same owner/backup locks that protect restoration from concurrent edits.

## Keep teaching archives compatible with disabled tmpfile
Cloudways production disables tmpfile(), causing school teaching backup creation and attachment restoration to fail. Use tempnam() plus fopen() for disk-backed streams; register paths before opening and close/unlink them in finally. Keep writer temporary paths until ZIP finalization. TeachingBackupArchiveTest runs archive round-trip and failure cleanup in a child PHP process with disable_functions=tmpfile because PHPUnit itself needs tmpfile().

## Keep school backup entry settings as a complete graph
School archive v3 includes teaching_entry_areas, teaching_entry_grading_parts and teaching_entry_definitions. Remap their owner and foreign IDs before inserting courses; partial restores clone settings to preserve other courses. Continue reading v1/v2, but reject archives whose courses reference omitted entry areas before queueing or creating safety backups. Refresh preview validation from archive contents, never trust cached summary validation.

New school archives use a Sodium secretstream envelope around the validated archive and an independent Ed25519 signature. Require `TEACHING_BACKUP_ACTIVE_KEY`, `TEACHING_BACKUP_KEYS`, `TEACHING_BACKUP_SIGNING_KEY_ID`, `TEACHING_BACKUP_SIGNING_SEED` and `TEACHING_BACKUP_VERIFICATION_KEYS` in production. The encryption key ring is a JSON object of Base64-encoded random 32-byte keys. Use an independently generated Base64-encoded 32-byte signing seed and a JSON ring of its corresponding and earlier Base64-encoded Ed25519 public keys. Retain old decryption keys and public verification keys before rotating. Domain-separated keys derived from `APP_KEY` are a local/testing convenience. New imports of unsigned files require admin confirmation for the actual uploaded SHA-256 and remain labeled as legacy after encryption and signing. Existing ZIP and JSON backups keep their legacy download and restore behavior.

## Synchronize course student rows once across identity aliases
A TeachingCourseStudent may have user, Import116 and linked-import-user identity keys. Process each stored row once, match all aliases before choosing active/deleted/omitted state, give active selection priority and consume all matched aliases. Looping mutations over the alias map can immediately soft-delete a row just updated or restored. Preserve removal protection across every alias.

## Remap saved work recipients during personal recovery
Administrator-approved student account remapping must also update user student_id references in work status.evaluation_pdfs, dispatch_notifications and dispatch_attempts, preserving null overall-PDF recipients. These keys contain registered user IDs; use the users mapping, not the mixed user/import116 course mapping. Preserve dispatch purpose, timestamps and restored private file bytes.

## Use verified Hopp pairs for cross-account data
Raw Hopp bookmarks select navigation targets. Cross-account content requires a durable credential-bound pair with active confirmed accounts and reciprocal links. Preserve independent module role, licence and MFA checks and explicit sharing. OVH personal roots also require the same verified email on both accounts.

Create a Hopp pairing only after the normal login flow verifies both accounts in the initiating browser. A protected target also needs a recent direct proof for that exact account before a fast switch. Preserve its original proof time and recheck the durable link while a fast-switched session stays active.
