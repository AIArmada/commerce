<?php

declare(strict_types=1);

namespace Fixture\FilamentShipping;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\ModelStates\State;

function mutate(Model $model, State $state): void
{
    $model->save();
    $state->transitionTo('next');
    OwnerCache::put(null, 'key', 1);
    RateLimiter::hit('key');
    OwnerCache::get(null, 'key');
}
