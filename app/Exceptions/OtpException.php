<?php

namespace App\Exceptions;

class OtpException extends \RuntimeException
{
    public function __construct(string $message, public string $reason = 'invalid', public ?int $retryAfter = null)
    {
        parent::__construct($message);
    }
}
