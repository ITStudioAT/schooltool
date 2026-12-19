<?php

return [
    'active_key' => env('PERSONAL_TEACHING_BACKUP_ACTIVE_KEY') ?: null,
    'keys' => env('PERSONAL_TEACHING_BACKUP_KEYS', '{}'),
    'max_count' => (int) env('PERSONAL_TEACHING_BACKUP_MAX_COUNT', 20),
    'max_bytes' => (int) env('PERSONAL_TEACHING_BACKUP_MAX_BYTES', 32 * 1024 * 1024 * 1024),
];
