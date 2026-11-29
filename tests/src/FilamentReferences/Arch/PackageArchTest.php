<?php

declare(strict_types=1);

arch('strict types across package source')
    ->expect('AIArmada\FilamentReferences')
    ->toUseStrictTypes();

arch('no debugging helpers, env(), or imperative sleep in package source')
    ->expect(['dd', 'dump', 'ray', 'var_dump', 'sleep', 'usleep', 'env'])
    ->each->not->toBeUsedIn('AIArmada\FilamentReferences');

arch('package source never imports host application code')
    ->expect('AIArmada\FilamentReferences')
    ->not->toUse('App');

arch('public Contracts and Data stay decoupled from Actions, Models, and Drivers')
    ->expect(['AIArmada\FilamentReferences\Contracts', 'AIArmada\FilamentReferences\Data'])
    ->not->toUse([
        'AIArmada\FilamentReferences\Actions',
        'AIArmada\FilamentReferences\Models',
        'AIArmada\FilamentReferences\Drivers',
        'AIArmada\FilamentReferences\Features',
        'Illuminate\Database\Eloquent',
        'Illuminate\Http',
    ]);
