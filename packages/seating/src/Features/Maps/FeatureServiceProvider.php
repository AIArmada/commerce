<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps;

use AIArmada\Seating\Contracts\SeatLayoutInterface;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use AIArmada\Seating\Features\Maps\Queries\EloquentMapsApi;
use AIArmada\Seating\Services\SeatLayoutRenderer;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SeatLayoutInterface::class, SeatLayoutRenderer::class);
        $this->app->bind(MapsApi::class, EloquentMapsApi::class);
    }
}
