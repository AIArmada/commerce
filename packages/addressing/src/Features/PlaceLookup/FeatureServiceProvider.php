<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\PlaceLookup;

use AIArmada\Addressing\Contracts\GoogleMapsInputNormalizer;
use AIArmada\Addressing\Contracts\GooglePlaceSelectionResolver;
use AIArmada\Addressing\Features\PlaceLookup\Actions\NormalizeGoogleMapsInputAction;
use AIArmada\Addressing\Features\PlaceLookup\Actions\ResolveGooglePlaceSelectionAction;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->singleton(GoogleMapsInputNormalizer::class, NormalizeGoogleMapsInputAction::class);
        $app->singleton(GooglePlaceSelectionResolver::class, ResolveGooglePlaceSelectionAction::class);
    }
}
