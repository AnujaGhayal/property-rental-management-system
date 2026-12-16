<?php

return [
    // log (local dev, default) | twilio | array (tests) | null
    'driver' => env('SMS_DRIVER', 'log'),
    'from' => env('SMS_FROM', 'PRMS'),
    'twilio' => [
        'sid' => env('TWILIO_SID'),
        'token' => env('TWILIO_AUTH_TOKEN'),
        'from' => env('TWILIO_FROM'),
    ],
];
