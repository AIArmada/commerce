<?php

declare(strict_types=1);

use AIArmada\Persons\Models\Person;
use AIArmada\Persons\Support\ModelResolver;
use Illuminate\Database\Eloquent\Relations\Relation;

if (! function_exists('persons_table')) {
    function persons_table(string $key, string $default): string
    {
        return config('persons.database.tables.' . $key, $default);
    }
}

if (! function_exists('persons_register_morph_map')) {
    function persons_register_morph_map(string $alias = 'person'): void
    {
        Relation::morphMap([$alias => ModelResolver::personClass()]);
    }
}
