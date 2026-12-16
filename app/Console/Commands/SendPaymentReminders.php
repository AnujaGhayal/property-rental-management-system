<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class SendPaymentReminders extends Command
{
    protected $signature = 'prms:payment-reminders';
    protected $description = 'Send instalment reminders (7/3/1 days before due, weekly when overdue)';

    public function handle(): int
    {
        $n = app(\App\Services\PaymentService::class)->sendReminders(); $this->info("Sent $n reminder(s).");
        return self::SUCCESS;
    }
}
