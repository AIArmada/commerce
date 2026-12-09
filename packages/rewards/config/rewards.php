<?php

declare(strict_types=1);

return [

    'owner' => [
        'enabled' => env('REWARDS_OWNER_ENABLED'),
        'include_global' => env('REWARDS_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('REWARDS_OWNER_AUTO_ASSIGN_ON_CREATE'),
    ],

    'currencies' => ['MYR', 'USD', 'SGD', 'IDR', 'THB', 'GBP', 'EUR', 'AUD'],

    'limits' => [
        'max_points' => 1000000,
        'max_minor_units' => 999999999999,
    ],

    'outcomes' => [], // Order matters: presets take the first two for Cash/Benefit, first four otherwise.

    'moderated_outcomes' => [],

    'recipient_types' => [],

    'cap_scopes' => [
        'recipient_source_component',
        'recipient_program_day',
        'recipient_program_month',
        'program_day',
        'program_total',
        'family_source_component',
    ],

    'payouts' => [
        'methods' => ['manual'],
        'operation_lease_seconds' => 300,
    ],

];
