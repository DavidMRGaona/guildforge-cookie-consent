<?php

declare(strict_types=1);

return [
    'consents' => [
        'label' => 'Cookie choices',
        'category' => 'What you chose about cookies while signed in: categories, date, browser and a fingerprint of the IP address',
        'purpose' => 'Being able to show what you consented to or rejected, and when',
        'record' => 'Choice of :date',
        'removed_category' => 'A category that no longer exists',
        'fields' => [
            'accepted' => 'Accepted categories',
            'rejected' => 'Rejected categories',
            'method' => 'How it was given',
            'browser' => 'Browser',
            'expires_at' => 'Expires',
        ],
    ],
];
