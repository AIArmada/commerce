<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\TestCase;
use AIArmada\FilamentPricing\Pages\ManagePricingSettings;

uses(TestCase::class);

it('exposes pricing settings form components for testing', function (): void {
    $components = ManagePricingSettings::getFormComponents();

    expect($components)->not()->toBeEmpty();
});

it('reads settings navigation from its own config keys rather than the resource group', function (): void {
    config()->set('filament-pricing.navigation.group', 'Pricing Resources');
    config()->set('filament-pricing.navigation.settings_group', 'Pricing Settings');
    config()->set('filament-pricing.pages.navigation_sort.settings', 42);

    expect(ManagePricingSettings::getNavigationGroup())->toBe('Pricing Settings')
        ->and(ManagePricingSettings::getNavigationSort())->toBe(42);

    config()->set('filament-pricing.pages.navigation_sort.settings', 'invalid');

    expect(ManagePricingSettings::getNavigationSort())->toBeNull();
});
