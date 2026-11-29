<?php

declare(strict_types=1);

arch('strict types across package source')
    ->expect('AIArmada\Checkout')
    ->toUseStrictTypes();

arch('no debugging helpers, env(), or imperative sleep in package source')
    ->expect(['dd', 'dump', 'ray', 'var_dump', 'sleep', 'usleep', 'env'])
    ->each->not->toBeUsedIn('AIArmada\Checkout');

arch('package source never imports host application code')
    ->expect('AIArmada\Checkout')
    ->not->toUse('App');

arch('public Contracts and Data stay decoupled from Actions, Models, and Drivers')
    ->expect(['AIArmada\Checkout\Contracts', 'AIArmada\Checkout\Data'])
    ->not->toUse([
        'AIArmada\Checkout\Actions',
        'AIArmada\Checkout\Models',
        'AIArmada\Checkout\Drivers',
        'AIArmada\Checkout\Features',
        'Illuminate\Database\Eloquent',
        'Illuminate\Http',
    ]);
