<?php

return [
    'vapid' => [
        'subject' => env('VAPID_SUBJECT', 'mailto:admin@example.com'),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
    ],

    // Seuls ces hébergeurs de notifications sont acceptés (protège contre l'envoi vers le réseau interne)
    'allowed_host_suffixes' => ['.googleapis.com', '.mozilla.com', '.windows.com', '.apple.com'],
];