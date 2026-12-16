<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class ExpireApprovals extends Command
{
    protected $signature = 'prms:expire-approvals';
    protected $description = 'Expire pending approval requests past their deadline';

    public function handle(): int
    {
        $n = app(\App\Services\ApprovalService::class)->expireStale(); $this->info("Expired $n approval(s).");
        return self::SUCCESS;
    }
}
