<?php

declare(strict_types=1);

use AIArmada\FilamentAffiliateNetwork\FilamentAffiliateNetworkServiceProvider;
use Spatie\LaravelPackageTools\PackageServiceProvider;

test('loads the affiliate network provider and navigation configuration', function (): void {
    expect(app()->getProvider(FilamentAffiliateNetworkServiceProvider::class))->toBeInstanceOf(PackageServiceProvider::class)
        ->and(app()->providerIsLoaded(FilamentAffiliateNetworkServiceProvider::class))->toBeTrue()
        ->and(config('filament-affiliate-network'))->not->toBeNull()
        ->and(config('filament-affiliate-network.navigation.group'))->not->toBeNull();
});
