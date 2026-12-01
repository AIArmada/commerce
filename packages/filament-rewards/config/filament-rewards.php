<?php

declare(strict_types=1);

return [

    'navigation' => [
        'group' => 'Rewards',

        'sort' => [
            'programs' => 1,
            'awards' => 2,
            'appeals' => 3,
            'funding' => 10,
            'payees' => 11,
            'payouts' => 12,
            'benefit_items' => 13,
            'benefit_grants' => 14,
            'recoveries' => 15,
            'fraud' => 16,
        ],
    ],

    'staff_roles' => ['super_admin', 'admin'],

    'platform_program_ability' => 'reward-platform',

    'owners' => [
        'types' => [
        ],
    ],

];
