<?php

declare(strict_types=1);

use AIArmada\Cashier\Drivers\GatewayHealthDriver;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;

uses(CashierTestCase::class);

it('reads the stripe credential used by the stripe client', function (): void {
    config()->set('cashier.secret', 'sk_live_cashier');
    config()->set('cashier.gateways.stripe.secret', 'sk_gateway_override');
    config()->set('services.stripe.secret', 'sk_services_fallback');

    $method = new ReflectionMethod(GatewayHealthDriver::class, 'stripeSecret');

    expect($method->invoke(new GatewayHealthDriver))->toBe('sk_live_cashier');
});

it('falls back to the services stripe credential when cashier has none', function (): void {
    config()->set('cashier.secret', null);
    config()->set('services.stripe.secret', 'sk_services_fallback');

    $method = new ReflectionMethod(GatewayHealthDriver::class, 'stripeSecret');

    expect($method->invoke(new GatewayHealthDriver))->toBe('sk_services_fallback');
});
