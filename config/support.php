<?php

return [
    /** Where companies email us. Replies to ticket emails come back here. */
    'email' => env('SUPPORT_EMAIL') ?: env('MAIL_FROM_ADDRESS'),

    /** Used by response targets that only count working hours. Holidays are edited in Settings. */
    'business' => [
        'days' => [1, 2, 3, 4, 5], // Monday to Friday
        'start' => env('BUSINESS_START', '08:00'),
        'end' => env('BUSINESS_END', '17:00'),
    ],

    /** Proves to browsers that alerts come from us. Made on first use. */
    'push_key' => env('PUSH_KEY_PATH', storage_path('app/push-key.pem')),

    'backup' => [
        'path' => env('BACKUP_PATH', storage_path('backups')),
        'password' => env('BACKUP_PASSWORD'),
        'keep_days' => (int) env('BACKUP_KEEP_DAYS', 14),
    ],
];
