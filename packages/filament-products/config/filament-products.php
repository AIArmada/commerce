<?php

declare(strict_types=1);

return [
    'navigation' => [
        'group' => 'Catalog',
        'resources' => [
            'products' => 1,
            'categories' => 2,
            'collections' => 3,
            'attributes' => 40,
            'attribute_groups' => 41,
            'attribute_sets' => 42,
        ],
    ],

    'features' => [
        'collections' => true,
        'attributes' => true,
    ],

    'import' => [
        'max_rows' => 1000,
        'max_file_kb' => 10240,
    ],
];
