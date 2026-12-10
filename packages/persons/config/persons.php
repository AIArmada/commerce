<?php

declare(strict_types=1);

use AIArmada\Persons\Models\Person;

return [

    // Host application may subclass Person. Resolved through ModelResolver.
    'models' => [
        'person' => env('PERSONS_MODEL_PERSON', Person::class),
        'country' => env('PERSONS_MODEL_COUNTRY'),
        'institution' => env('PERSONS_MODEL_INSTITUTION'),
    ],

    // Optional integration toggles.
    'integrations' => [
        'addressing' => [
            'enabled' => (bool) env('PERSONS_ADDRESSING_ENABLED', true),
        ],
    ],

];
