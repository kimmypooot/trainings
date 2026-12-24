<?php

namespace App\Console\Commands;

use App\Support\ImisStaffSync;
use Illuminate\Console\Command;

class SyncImisStaff extends Command
{
    protected $signature = 'tims:sync-imis-staff';

    protected $description = 'Bring staff accounts in step with their name, email, role and office in IMIS';

    public function handle(): int
    {
        $counts = ImisStaffSync::run();

        if ($counts === null) {
            $this->warn('IMIS could not be read. Nothing was changed.');

            return self::FAILURE;
        }

        $this->info("{$counts['updated']} updated, {$counts['ended']} ended, {$counts['restored']} restored.");

        return self::SUCCESS;
    }
}
