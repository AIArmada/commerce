<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\AffiliateNetworkServiceProvider;
use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Contracts\Fulfillment;
use AIArmada\AffiliateNetwork\Contracts\NetworkLedger;
use AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Drivers\Affiliates\AffiliatesIntegration;
use AIArmada\AffiliateNetwork\Drivers\ExternalProgramAttributionAuthority;
use AIArmada\AffiliateNetwork\Drivers\PayoutFulfillmentRouter;
use AIArmada\AffiliateNetwork\Drivers\UserKeyIdentityDriver;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;
use AIArmada\Affiliates\Features\Conversions\Api\OrderCommissionPipeline;
use AIArmada\Affiliates\Features\Conversions\EntryPoints\Listeners\RecordCommissionForOrder;
use AIArmada\Cart\Runtime\CartManagerInterface;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Foundation\Application;

test('installing affiliates does not enable the network integration', function (): void {
    app()->instance(CartManagerInterface::class, mock(CartManagerInterface::class));

    expect(app(AffiliateIdentityResolver::class))->toBeInstanceOf(UserKeyIdentityDriver::class)
        ->and(app(Fulfillment::class))->toBeInstanceOf(PayoutFulfillmentRouter::class)
        ->and(app(Fulfillment::class)->fulfillsAutomatically(PayoutOperator::HostManual))->toBeFalse()
        ->and(app(ProgramAttributionAuthority::class))->toBeInstanceOf(ExternalProgramAttributionAuthority::class)
        ->and(app()->bound(NetworkLedger::class))->toBeFalse()
        ->and(app()->bound(AffiliateNetworkServiceProvider::LOCAL_READER_KEY))->toBeFalse()
        ->and(app(OrderCommissionPipeline::class))->toBeInstanceOf(RecordCommissionForOrder::class);
});

test('explicit integration fails closed without the engine contracts', function (): void {
    $application = mock(Application::class);
    $application->shouldReceive('bound')->andReturnFalse();

    expect(fn () => AffiliatesIntegration::register($application))
        ->toThrow(AffiliatesNotInstalled::class);
});

test('standalone network requires the external program decision without calculating it', function (): void {
    $authority = app(ProgramAttributionAuthority::class);
    $touch = CarbonImmutable::now();

    expect(fn () => $authority->decide(null, $touch, null, null, false))->toThrow(InvalidArgumentException::class)
        ->and($authority->decide($touch, $touch, 'network', 'external_verified', false))->toBe([
            'attribution_winner' => 'network',
            'attribution_decision_reason' => 'external_verified',
        ]);
});

test('managed attribution fails closed without the Affiliates integration', function (): void {
    expect(fn () => app(ProgramAttributionAuthority::class)->decide(null, CarbonImmutable::now(), 'network', 'external_verified', true))
        ->toThrow(AffiliatesNotInstalled::class);
});
