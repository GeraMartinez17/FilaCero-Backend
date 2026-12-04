<?php

$configuredOrigins = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))
)));
$webOrigin = trim((string) env('WEB_ORIGIN', 'http://localhost:5173'));
$localOrigins = env('APP_ENV') === 'local' ? ['http://localhost:8081'] : [];

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => array_values(array_unique(array_filter(array_merge(
        $localOrigins,
        $configuredOrigins,
        [$webOrigin]
    )))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Authorization', 'Content-Type', 'Accept', 'X-Requested-With', 'X-CSRF-Token'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => true,
];
