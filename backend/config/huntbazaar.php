<?php

return [
    'event' => [
        'name' => env('HUNTBAZAAR_EVENT_NAME', 'HUNTBAZAAR'),
        'date' => env('HUNTBAZAAR_EVENT_DATE'),
        'timezone' => env('HUNTBAZAAR_EVENT_TIMEZONE', 'Asia/Jakarta'),
        'start_at' => env('HUNTBAZAAR_EVENT_START_AT'),
        'venue' => env('HUNTBAZAAR_EVENT_VENUE'),
    ],

    'deadline' => [
        'technical_test_received_at' => env('HUNTBAZAAR_TECHNICAL_TEST_RECEIVED_AT'),
        'override_at' => env('HUNTBAZAAR_REGISTRATION_DEADLINE_AT'),
        'timezone' => env('HUNTBAZAAR_DEADLINE_TIMEZONE', 'Asia/Jakarta'),
        'calculation' => env('HUNTBAZAAR_DEADLINE_CALCULATION', 'one_calendar_month'),
    ],

    'invitation' => [
        'path' => trim((string) env('HUNTBAZAAR_INVITATION_URL_PATH', '/invitation'), '/'),
    ],

    'registration' => [
        'code' => [
            'prefix' => env('HUNTBAZAAR_REGISTRATION_CODE_PREFIX', 'HBZ'),
            'random_length' => (int) env('HUNTBAZAAR_REGISTRATION_CODE_RANDOM_LENGTH', 6),
        ],
    ],

    'notification' => [
        'thank_you_delay_seconds' => (int) env('HUNTBAZAAR_THANK_YOU_DELAY_SECONDS', 3600),
    ],
];
