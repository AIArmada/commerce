<?php

declare(strict_types=1);

use AIArmada\Cashier\Contracts\GatewayContract;
use AIArmada\Cashier\Contracts\InvoiceContract;
use AIArmada\Cashier\GatewayManager;
use AIArmada\Cashier\Queries\CustomerInvoicesQuery;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use AIArmada\Commerce\Tests\Cashier\Fixtures\User;
use Carbon\CarbonImmutable;

uses(CashierTestCase::class);

it('applies the merged limit after the global invoice sort', function (): void {
    config()->set('cashier.gateways', [
        'stripe' => ['driver' => 'stripe'],
        'chip' => ['driver' => 'chip'],
    ]);

    $user = new User;
    $user->forceFill(['id' => 1, 'name' => 'Invoice customer', 'email' => 'invoice-customer@example.com']);
    $user->exists = true;

    $invoice = static function (string $id, CarbonImmutable $date): InvoiceContract {
        $mock = Mockery::mock(InvoiceContract::class);
        $mock->shouldReceive('date')->andReturn($date);
        $mock->shouldReceive('id')->andReturn($id);

        return $mock;
    };

    $stripe = $invoice('in_old', CarbonImmutable::now()->subDays(5));
    $chip = $invoice('in_new', CarbonImmutable::now());

    $stripeGateway = Mockery::mock(GatewayContract::class);
    $stripeGateway->shouldReceive('invoices')->once()->andReturn(collect([$stripe]));
    $chipGateway = Mockery::mock(GatewayContract::class);
    $chipGateway->shouldReceive('invoices')->once()->andReturn(collect([$chip]));

    $manager = app(GatewayManager::class);
    $manager->forgetDrivers();
    $manager->extend('stripe', fn () => $stripeGateway);
    $manager->extend('chip', fn () => $chipGateway);

    $records = app(CustomerInvoicesQuery::class)->records($user, 1);

    expect($records)->toHaveCount(1)
        ->and($records->first()->id())->toBe('in_new');
});
