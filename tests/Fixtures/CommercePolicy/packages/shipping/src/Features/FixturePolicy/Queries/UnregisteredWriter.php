<?php

declare(strict_types=1);

namespace AIArmada\Shipping\Features\FixturePolicy\Queries;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\ModelStates\State;

final readonly class UnregisteredWriter
{
    public function handle(State $state, Model $model): void
    {
        $state->transitionTo('next');
        OwnerCache::put(null, 'key', 1);
        OwnerFilesystem::delete(null, 'file');
        RateLimiter::hit('key');
        OwnerCache::get(null, 'key');
        $model->save();
    }
}
