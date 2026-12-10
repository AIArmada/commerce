<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Backorders;

use AIArmada\Inventory\Features\Backorders\Persistence\BackorderService;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(\AIArmada\Inventory\Features\Backorders\Extensions\LocationReferences::class, \AIArmada\Inventory\Contracts\LocationReferenceCheck::class);

        $app->singleton(BackorderService::class);
    }
}
