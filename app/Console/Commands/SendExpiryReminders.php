<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class SendExpiryReminders extends Command
{
    protected $signature = 'prms:expiry-reminders';
    protected $description = 'Warn tenants and landlords 30/15/7/1 days before agreement expiry';

    public function handle(): int
    {
        $n = app(\App\Services\ExpiryReminderService::class)->send(); $this->info("Sent $n expiry reminder(s).");
        return self::SUCCESS;
    }
}
