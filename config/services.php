<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    */

    // MINSAL API Personas (OAuth2 client credentials).
    'api_personas' => [
        'url' => env('API_PERSONAS_URL'),
        'token_url' => env('API_PERSONAS_TOKEN_URL'),
        'key' => env('API_PERSONAS_KEY'),
        'secret' => env('API_PERSONAS_SECRET'),
        'timeout' => env('API_PERSONAS_TIMEOUT', 15),
    ],

];
