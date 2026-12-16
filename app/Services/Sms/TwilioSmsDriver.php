<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;

/**
 * Production SMS driver (Twilio REST API). Requires TWILIO_SID, TWILIO_AUTH_TOKEN and TWILIO_FROM.
 * NOTE: not exercised against the live service in this repository (no credentials available).
 */
class TwilioSmsDriver implements SmsDriver
{
    public function send(string $to, string $message): array
    {
        $c = config('sms.twilio');
        if (! $c['sid'] || ! $c['token'] || ! $c['from']) {
            return ['ok' => false, 'error' => 'Twilio credentials are not configured'];
        }
        $res = Http::asForm()->withBasicAuth($c['sid'], $c['token'])
            ->post("https://api.twilio.com/2010-04-01/Accounts/{$c['sid']}/Messages.json", ['To' => $to, 'From' => $c['from'], 'Body' => $message]);

        return $res->successful() ? ['ok' => true, 'id' => $res->json('sid')] : ['ok' => false, 'error' => $res->json('message') ?? 'HTTP '.$res->status()];
    }
}
