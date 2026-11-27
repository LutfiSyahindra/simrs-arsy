<?php

return [
    'epasien_callback_token' => env('ANJUNGAN_EPASIEN_CALLBACK_TOKEN'),

    // Trusted hospital middleware implementing /lookup and /confirm.
    'services' => [
        'epasien' => [
            'url' => env('ANJUNGAN_EPASIEN_URL'),
            'token' => env('ANJUNGAN_EPASIEN_TOKEN'),
        ],
        'mjkn' => [
            'url' => env('ANJUNGAN_MJKN_URL'),
            'token' => env('ANJUNGAN_MJKN_TOKEN'),
        ],
        'sep' => [
            'url' => env('ANJUNGAN_SEP_URL'),
            'token' => env('ANJUNGAN_SEP_TOKEN'),
        ],
    ],
];
