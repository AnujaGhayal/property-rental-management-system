<?php

namespace App\Services\Sms;

interface SmsDriver
{
    /** @return array{ok:bool, id?:string, error?:string} */
    public function send(string $to, string $message): array;
}
