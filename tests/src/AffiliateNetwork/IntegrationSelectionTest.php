<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\AffiliateNetworkServiceProvider;
use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Contracts\Fulfillment;
use AIArmada\AffiliateNetwork\Contracts\NetworkLedger;
use AIArmada\AffiliateNetwork\Drivers\Affiliates\AffiliatesIntegration;
use AIArmada\AffiliateNetwork\Drivers\HostManualFulfillmentDriver;
use AIArmada\AffiliateNetwork\Drivers\UserKeyIdentityDriver;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;
use AIArmada\Affiliates\Features\Conversions\Api\OrderCommissionRegistration;
use AIArmada\Affiliates\Features\Conversions\EntryPoints\Listeners\RegisterOrderCommissionListener;
use Illuminate\Foundation\Application;

test('installing affiliates does not enable the network integration', function (): void {
    expect(app(AffiliateIdentityResolver::class))->toBeInstanceOf(UserKeyIdentityDriver::class)
        ->and(app(Fulfillment::class))->toBeInstanceOf(HostManualFulfillmentDriver::class)
        ->and(app()->bound(NetworkLedger::class))->toBeFalse()
        ->and(app()->bound(AffiliateNetworkServiceProvider::LOCAL_READER_KEY))->toBeFalse()
        ->and(app(OrderCommissionRegistration::class))->toBeInstanceOf(RegisterOrderCommissionListener::class);
});

test('explicit integration fails closed without the engine contracts', function (): void {
    expect(fn () => AffiliatesIntegration::register(new Application))
        ->toThrow(AffiliatesNotInstalled::class);
});
