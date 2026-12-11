<?php

return [
    'active_key' => env('TEACHING_BACKUP_ACTIVE_KEY') ?: null,
    'keys' => env('TEACHING_BACKUP_KEYS', '{}'),
    'signing_key_id' => env('TEACHING_BACKUP_SIGNING_KEY_ID') ?: null,
    'signing_seed' => env('TEACHING_BACKUP_SIGNING_SEED'),
    'verification_keys' => env('TEACHING_BACKUP_VERIFICATION_KEYS', '{}'),
    'legacy_provenance_keys' => env('TEACHING_BACKUP_LEGACY_PROVENANCE_KEYS', '{}'),
    'legacy_provenance_references' => env('TEACHING_BACKUP_LEGACY_PROVENANCE_REFERENCES', '[]'),
];
