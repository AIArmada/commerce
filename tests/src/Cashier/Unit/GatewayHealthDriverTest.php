<?php

declare(strict_types=1);

use AIArmada\Cashier\Drivers\GatewayHealthDriver;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;

uses(CashierTestCase::class);

it('changes the Stripe health fingerprint only when the runtime credential changes', function (): void {
    config()->set('cashier.secret', null);
    config()->set('services.stripe.secret', null);
    $driver = new GatewayHealthDriver;
    $unconfigured = $driver->fingerprint('stripe');

    config()->set('services.stripe.secret', 'sk_unrelated_services');
    expect($driver->fingerprint('stripe'))->toBe($unconfigured);

    config()->set('cashier.secret', 'sk_configured_cashier');
    expect($driver->fingerprint('stripe'))->not->toBe($unconfigured);
});

it('reports Stripe as unconfigured when the runtime credential is absent', function (): void {
    config()->set('cashier.secret', null);

    expect((new GatewayHealthDriver)->probe('stripe'))->toBe('not_configured');
});
