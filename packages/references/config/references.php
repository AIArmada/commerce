<?php

declare(strict_types=1);

return [
    'owner' => [
        'enabled' => env('REFERENCES_OWNER_ENABLED'),
        'include_global' => env('REFERENCES_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('REFERENCES_OWNER_AUTO_ASSIGN_ON_CREATE'),
    ],
    'slug' => [
        'source' => env('REFERENCES_SLUG_SOURCE', 'title'),
        'max_length' => (int) env('REFERENCES_SLUG_MAX_LENGTH', 200),
    ],
    'media' => [
        'disk' => 'public',
    ],
];
