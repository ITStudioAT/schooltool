<?php

namespace App\Console\Commands;

use App\Services\AdminSecurityAuditArchive;
use Illuminate\Console\Command;
use Throwable;

class AdminSecurityAuditArchiveVerifyCommand extends Command
{
    protected $signature = 'security:audit-archive-verify {object : The event object path to recover}';

    protected $description = 'Verify that an encrypted administrative audit event can be recovered';

    public function handle(AdminSecurityAuditArchive $archive): int
    {
        try {
            $archive->recover($this->argument('object'));
        } catch (Throwable) {
            $this->error('Audit archive recovery verification failed.');

            return self::FAILURE;
        }

        $this->info('Audit archive recovery verified.');

        return self::SUCCESS;
    }
}
