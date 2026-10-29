<?php

return [
    // Add independently configured channel instances here; never expose these to clients.
    'channels' => [
        'wanzihk' => [
            'driver' => 'wanzihk',
            'user_id' => env('WANZIHK_USER_ID', ''),
            'token' => env('WANZIHK_API_TOKEN', ''),
            // Example after supplier confirmation: {"3":"socks5"}. No guessed defaults.
            'protocol_map' => json_decode(env('WANZIHK_PROTOCOL_MAP', '{}'), true) ?: [],
        ],
    ],
];
