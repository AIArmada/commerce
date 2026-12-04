<?php

declare(strict_types=1);

use AIArmada\Affiliates\Support\Integrations\CartBridge;
use AIArmada\Affiliates\Support\Integrations\VoucherBridge;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Policies\AffiliateConversionPolicy;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Policies\AffiliatePayoutPolicy;
use AIArmada\FilamentAffiliates\Features\Payouts\Queries\PayoutExportService;
use AIArmada\FilamentAffiliates\Features\Reporting\Queries\AffiliateStatsAggregator;
use AIArmada\FilamentAffiliates\FilamentAffiliatesPlugin;

it('registers shared affiliate services as singletons', function (): void {
    foreach ([FilamentAffiliatesPlugin::class, AffiliateStatsAggregator::class, CartBridge::class, VoucherBridge::class, PayoutExportService::class] as $service) {
        expect(app($service))->toBe(app($service));
    }
});

it('registers AffiliatePayoutPolicy in Gate', function (): void {
    $policy = app(AffiliatePayoutPolicy::class);

    expect($policy)->toBeInstanceOf(AffiliatePayoutPolicy::class);
});

it('registers AffiliateConversionPolicy in Gate', function (): void {
    $policy = app(AffiliateConversionPolicy::class);

    expect($policy)->toBeInstanceOf(AffiliateConversionPolicy::class);
});
