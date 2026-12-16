<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class SyncRentals extends Command
{
    protected $signature = 'prms:sync-rentals';
    protected $description = 'Activate, expire and release rentals according to dates and conditions';

    public function handle(): int
    {
        $n = app(\App\Services\RentalLifecycleService::class)->syncAll(); $this->info("Synced $n rental(s).");
        return self::SUCCESS;
    }
}
