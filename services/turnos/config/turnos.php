<?php

return [
    'default_timezone' => env('DEFAULT_TIMEZONE', 'America/Mexico_City'),
    'near_turn_position' => max(1, (int) env('NEAR_TURN_POSITION', 3)),
    'notification_info_ttl_minutes' => max(1, (int) env('NOTIF_INFO_TTL_MINUTES', 120)),
    'notification_urgent_ttl_minutes' => max(1, (int) env('NOTIF_URGENT_TTL_MINUTES', 15)),
];
