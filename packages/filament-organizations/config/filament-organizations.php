<?php

declare(strict_types=1);

return [
    'navigation' => [
        'group' => 'Organizations',
        'sort' => 10,
    ],

    'resources' => [
        'enabled' => true,
    ],

    'rate_limits' => [
        'create_per_hour' => 10,
    ],
];
