<?php

namespace App\Services;

use JsonException;

final class TeachingBackupTemporaryFile
{
    public readonly string $path;

    public function __construct()
    {
        $path = tempnam(sys_get_temp_dir(), 'schooltool-backup-');

        if ($path === false) {
            throw new JsonException('A private temporary backup file could not be created.');
        }

        $this->path = $path;
    }

    public function __destruct()
    {
        if (isset($this->path)) {
            @unlink($this->path);
        }
    }
}
