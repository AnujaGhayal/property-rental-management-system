<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class ExpireReservations extends Command
{
    protected $signature = 'prms:expire-reservations';
    protected $description = 'Release unit reservations whose deadline passed';

    public function handle(): int
    {
        $n = app(\App\Services\RentalApplicationService::class)->expireReservations(); $this->info("Expired $n reservation(s).");
        return self::SUCCESS;
    }
}
