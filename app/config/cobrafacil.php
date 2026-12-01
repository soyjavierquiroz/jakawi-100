<?php

return [
    'enabled' => env('COBRAFACIL_ENABLED', false),
    'base_url' => 'https://api.cobrafacil.click/api',
    'api_key' => env('COBRAFACIL_API_KEY'),
    'secret' => env('COBRAFACIL_SECRET'),
    'account' => env('COBRAFACIL_ACCOUNT'),
    'holder' => env('COBRAFACIL_HOLDER'),
    'expiration_minutes' => 30,
];
