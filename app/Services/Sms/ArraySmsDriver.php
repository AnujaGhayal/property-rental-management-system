<?php

namespace App\Services\Sms;

/** In-memory driver used by the automated tests. */
class ArraySmsDriver implements SmsDriver
{
    public static array $sent = [];

    public function send(string $to, string $message): array
    {
        self::$sent[] = ['to' => $to, 'message' => $message];
        return ['ok' => true, 'id' => 'array-'.count(self::$sent)];
    }

    public static function reset(): void { self::$sent = []; }
    public static function last(): ?array { return self::$sent ? end(self::$sent) : null; }
}
