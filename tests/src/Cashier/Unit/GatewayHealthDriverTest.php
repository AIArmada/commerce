<?php

declare(strict_types=1);

use AIArmada\Cashier\Drivers\GatewayHealthDriver;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;

uses(CashierTestCase::class);

it('reports absent Stripe credentials and fingerprints only the runtime credential', function (): void {
    config()->set('cashier.secret', null);
    config()->set('services.stripe.secret', null);
    $driver = new GatewayHealthDriver;
    $unconfigured = $driver->fingerprint('stripe');

    expect($driver->probe('stripe'))->toBe('not_configured');

    config()->set('services.stripe.secret', 'sk_unrelated_services');
    expect($driver->fingerprint('stripe'))->toBe($unconfigured);

    config()->set('cashier.secret', 'sk_configured_cashier');
    expect($driver->fingerprint('stripe'))->not->toBe($unconfigured);
});
