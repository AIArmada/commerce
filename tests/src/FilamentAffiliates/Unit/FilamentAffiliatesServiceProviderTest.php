<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Support\Integrations\CartBridge;
use AIArmada\Affiliates\Support\Integrations\VoucherBridge;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Policies\AffiliateConversionPolicy;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Policies\AffiliatePayoutPolicy;
use AIArmada\FilamentAffiliates\Features\Payouts\Queries\PayoutExportService;
use AIArmada\FilamentAffiliates\Features\Reporting\Queries\AffiliateStatsAggregator;
use AIArmada\FilamentAffiliates\FilamentAffiliatesPlugin;
use Illuminate\Support\Facades\Gate;

it('registers shared affiliate services as singletons', function (): void {
    foreach ([FilamentAffiliatesPlugin::class, AffiliateStatsAggregator::class, CartBridge::class, VoucherBridge::class, PayoutExportService::class] as $service) {
        expect(app($service))->toBe(app($service));
    }
});

it('registers affiliate payout and conversion policies in Gate', function (): void {
    expect(Gate::getPolicyFor(AffiliatePayout::class))->toBeInstanceOf(AffiliatePayoutPolicy::class)
        ->and(Gate::getPolicyFor(AffiliateConversion::class))->toBeInstanceOf(AffiliateConversionPolicy::class);
});
