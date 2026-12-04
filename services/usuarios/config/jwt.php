<?php

return [
    'issuer' => env('JWT_ISSUER', 'filacero-usuarios'),
    'audience' => env('JWT_AUDIENCE', 'filacero-api'),
    'kid' => env('JWT_KID', 'filacero-key-1'),
    'ttl_minutes' => (int) env('JWT_TTL_MINUTES', 60),
    'refresh_ttl_days' => (int) env('REFRESH_TTL_DAYS', 14),
    'reuse_grace_seconds' => (int) env('REFRESH_REUSE_GRACE_SECONDS', 10),
    'private_key_path' => env('JWT_PRIVATE_KEY_PATH', 'storage/keys/private.pem'),
    'public_key_path' => env('JWT_PUBLIC_KEY_PATH', 'storage/keys/public.pem'),
    'private_key_base64' => env('JWT_PRIVATE_KEY_BASE64'),
    'public_key_base64' => env('JWT_PUBLIC_KEY_BASE64'),
    'cookie_secure' => (bool) env('COOKIE_SECURE', false),
    'cookie_same_site' => env('COOKIE_SAMESITE', 'strict'),
    'refresh_cookie_name' => env('COOKIE_SECURE', false) ? '__Secure-fc_refresh' : 'fc_refresh',
    'web_origin' => env('WEB_ORIGIN', 'http://localhost:5173'),
    'internal_key_turnos_usuarios' => env('INTERNAL_KEY_TURNOS_USUARIOS'),
];
