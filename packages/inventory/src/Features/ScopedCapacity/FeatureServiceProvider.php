<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\ScopedCapacity;

use AIArmada\Inventory\Contracts\ScopedCapacityReservationServiceInterface;
use AIArmada\Inventory\Features\ScopedCapacity\Persistence\ScopedCapacityReservations;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(ScopedCapacityReservationServiceInterface::class, ScopedCapacityReservations::class);
    }
}
