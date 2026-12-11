<?php

// Most of these can be changed by an admin on the Settings pages. See App\Services\Support\Settings.

return [
    /** Where companies email us. Replies to ticket emails come back here. */
    'email' => env('SUPPORT_EMAIL') ?: env('MAIL_FROM_ADDRESS'),

    /** Used by response targets that only count working hours. Holidays are edited in Settings. */
    'business' => [
        'days' => [1, 2, 3, 4, 5], // Monday to Friday
        'start' => env('BUSINESS_START', '08:00'),
        'end' => env('BUSINESS_END', '17:00'),
    ],

    'tickets' => [
        'auto_assign' => true,
        'auto_close_days' => 3, // After being resolved. 0 means never.
        'reopen_days' => 7, // A later reply starts a new ticket.
    ],

    'late' => [
        'warn_percent' => 75, // How much of the time is used up when we warn.
        'repeat_minutes' => 15, // An urgent ticket nobody has answered is raised again this often...
        'repeats' => 4, // ...this many times.
    ],

    /** Ringing our phones about urgent tickets. */
    'pager' => [
        'enabled' => false,
        'partial' => true, // Ring for S2 as well as S1?
        'librenms' => 'all', // all, s1_only, or off
        'audience' => 'on_call', // on_call, assignee_and_on_call, or team_and_on_call
        'escalate_minutes' => 5, // Then the supervisors' phones ring too.
        'give_up_hours' => 4, // Stop ringing after this many hours if nobody answers.
        // How each person is reached, in order. Each step waits this many minutes after the one before, unless someone is on it by then.
        'steps' => [
            ['channel' => 'web', 'wait' => 0],
            ['channel' => 'ntfy', 'wait' => 0],
            ['channel' => 'telegram', 'wait' => 2],
            ['channel' => 'sms', 'wait' => 5],
        ],
    ],

    'email_companies' => true,
    'urgent_emails' => true,
    'ticket_emails' => true,
    'monthly_reports' => true,
    'payment_reminders' => true,

    // Each working morning, those of our team who turn it on get a summary of their day. Written by the AI when it is on.
    'briefing' => ['at' => '07:30'],

    // How long the audit log keeps what people did.
    'audit' => ['keep_days' => 365],

    // Bills for companies: emailed this many days before each is due, and weekly once late.
    'billing' => [
        'company_emails' => true,
        'days_before' => 7,
        // How to pay the business, printed on bills. Each of our team adds their own on their profile.
        'payment_details' => null,
        // On bills and receipts, under the business name.
        'business_address' => null,
        'business_tin' => null,
        // "Official Receipt" only once the business has receipts registered with the BIR.
        'receipt_title' => 'Acknowledgement Receipt',
        'email_receipts' => true,
        // Such as GCash and BPI, each with its QR code: a list of {name, account, qr}.
        'ways_to_pay' => [],
    ],

    'passwords' => [
        'min' => 10,
        'temporary_days' => 7,
    ],

    /** Proves to browsers that alerts come from us. Made on first use. */
    'push_key' => env('PUSH_KEY_PATH', storage_path('app/push-key.pem')),

    'backup' => [
        'at' => '02:00',
        'path' => env('BACKUP_PATH', storage_path('backups')),
        'password' => env('BACKUP_PASSWORD'),
        'keep_days' => (int) env('BACKUP_KEEP_DAYS', 14),
    ],
];
