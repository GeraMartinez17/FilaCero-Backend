<?php

return [
    'issuer' => env('JWT_ISSUER', 'filacero-usuarios'),
    'audience' => env('JWT_AUDIENCE', 'filacero-api'),
    'kid' => env('JWT_KID', 'filacero-key-1'),
    'ttl_minutes' => (int) env('JWT_TTL_MINUTES', 60),
    'public_key_path' => env('JWT_PUBLIC_KEY_PATH', 'storage/keys/public.pem'),
    'public_key_base64' => env('JWT_PUBLIC_KEY_BASE64'),
];
