<?php

declare(strict_types=1);

return [
    'navigation' => [
        'enabled' => true,
        'group' => 'References',
        'sort' => 80,
    ],

    'features' => [
        'media' => true,
        'media_max_size_kb' => 5120,
        'gallery_max_files' => 20,
        'contributor_types' => [],
    ],

    'resources' => [
        'references' => [
            'enabled' => true,
            'read_only' => false,
        ],
    ],
];
