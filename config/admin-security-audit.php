<?php

return [
    'database_days' => (int) env('SCHOOLTOOL_SECURITY_AUDIT_DATABASE_DAYS', 90),
    'archive_days' => (int) env('SCHOOLTOOL_SECURITY_AUDIT_ARCHIVE_DAYS', 365),
    'active_key' => env('SCHOOLTOOL_SECURITY_AUDIT_ACTIVE_KEY'),
    'keys' => env('SCHOOLTOOL_SECURITY_AUDIT_KEYS', '{}'),
];
