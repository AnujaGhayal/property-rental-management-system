<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;

/**
 * Development driver: writes SMS text to storage/logs/sms.log instead of sending it.
 * Outside local/testing environments digits are masked so OTPs never reach logs.
 */
class LogSmsDriver implements SmsDriver
{
    public function send(string $to, string $message): array
    {
        $safe = app()->environment('local', 'testing') ? $message : preg_replace('/\d{4,8}/', '******', $message);
        Log::channel('sms')->info("SMS to {$to}: {$safe}");
        return ['ok' => true, 'id' => 'log-'.uniqid()];
    }
}
