<?php

namespace App\Services\Sms;

class SmsManager
{
    public function driver(?string $name = null): SmsDriver
    {
        return match ($name ?? config('sms.driver')) {
            'twilio' => new TwilioSmsDriver,
            'array' => new ArraySmsDriver,
            'null' => new NullSmsDriver,
            default => new LogSmsDriver,
        };
    }

    public function send(string $to, string $message): array
    {
        return $this->driver()->send($to, $message);
    }
}
