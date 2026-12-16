<?php

namespace App\Services\Sms;

class NullSmsDriver implements SmsDriver
{
    public function send(string $to, string $message): array
    {
        return ['ok' => false, 'error' => 'SMS disabled (SMS_DRIVER=null)'];
    }
}
