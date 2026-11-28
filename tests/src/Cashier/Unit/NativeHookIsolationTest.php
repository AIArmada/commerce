<?php

declare(strict_types=1);

use AIArmada\Cashier\Drivers\Chip\ChipPaymentMethod;
use AIArmada\Cashier\Drivers\ChipGateway;
use AIArmada\Cashier\Drivers\StripeGateway;
use AIArmada\CashierChip\Billing\Billable as ChipBillable;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use AIArmada\Commerce\Tests\Cashier\Fixtures\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Laravel\Cashier\Billable as StripeBillable;
use Stripe\PaymentMethod;

uses(CashierTestCase::class);

final class ChipNativeHookProbe extends User
{
    use ChipBillable;

    public int $invoiceCalls = 0;

    public int $paymentMethodCalls = 0;

    public int $defaultMethodCalls = 0;

    public int $findMethodCalls = 0;

    public function gatewayId(?string $gateway = null): ?string
    {
        return null;
    }

    public function invoices(?int $limit = 25): Collection
    {
        $this->invoiceCalls++;

        return collect();
    }

    public function paymentMethods(?string $type = null): Collection
    {
        $this->paymentMethodCalls++;

        return collect();
    }

    public function findPaymentMethod(string $paymentMethodId): mixed
    {
        $this->findMethodCalls++;

        return null;
    }

    public function defaultPaymentMethod(): mixed
    {
        $this->defaultMethodCalls++;

        return null;
    }
}

final class StripeNativeHookProbe extends User
{
    use StripeBillable;

    public int $invoiceCalls = 0;

    public int $paymentMethodCalls = 0;

    public int $defaultMethodCalls = 0;

    public int $findMethodCalls = 0;

    public function gatewayId(?string $gateway = null): ?string
    {
        return $this->stripe_id;
    }

    public function invoices(bool $includePending = false, array $parameters = []): Collection
    {
        $this->invoiceCalls++;

        return collect();
    }

    public function paymentMethods(?string $type = null, array $parameters = []): Collection
    {
        $this->paymentMethodCalls++;

        return collect();
    }

    public function findPaymentMethod(PaymentMethod | string $paymentMethod): ?Laravel\Cashier\PaymentMethod
    {
        $this->findMethodCalls++;

        return null;
    }

    public function defaultPaymentMethod(): mixed
    {
        $this->defaultMethodCalls++;

        return null;
    }
}

function nativeHookProbe(string $class): User
{
    $billable = new $class;
    $billable->forceFill([
        'id' => random_int(1000, 9999),
        'name' => 'Native Hook Probe',
        'email' => $class . '-' . random_int(1000, 9999) . '@example.com',
        'stripe_id' => 'cus_native_probe',
    ]);
    $billable->exists = true;

    return $billable;
}

it('never invokes chip native hooks from the stripe gateway', function (): void {
    config()->set('commerce-support.owner.enabled', false);

    $billable = nativeHookProbe(ChipNativeHookProbe::class);
    $gateway = new StripeGateway([]);

    $gateway->invoices($billable);
    $gateway->paymentMethods($billable);
    $gateway->defaultPaymentMethod($billable);
    $gateway->findPaymentMethod($billable, 'pm_probe');

    expect($billable->invoiceCalls)->toBe(0)
        ->and($billable->paymentMethodCalls)->toBe(0)
        ->and($billable->defaultMethodCalls)->toBe(0)
        ->and($billable->findMethodCalls)->toBe(0);
});

it('never invokes stripe native hooks from the chip gateway', function (): void {
    config()->set('commerce-support.owner.enabled', false);

    $billable = nativeHookProbe(StripeNativeHookProbe::class);
    $gateway = new ChipGateway([]);

    $gateway->invoices($billable);
    $gateway->paymentMethods($billable);
    $gateway->defaultPaymentMethod($billable);
    $gateway->findPaymentMethod($billable, 'pm_probe');

    expect($billable->invoiceCalls)->toBe(0)
        ->and($billable->paymentMethodCalls)->toBe(0)
        ->and($billable->defaultMethodCalls)->toBe(0)
        ->and($billable->findMethodCalls)->toBe(0);
});

it('still invokes the matching native hooks for each provider', function (): void {
    config()->set('commerce-support.owner.enabled', false);

    $chip = nativeHookProbe(ChipNativeHookProbe::class);
    $chipGateway = new ChipGateway([]);
    $chipGateway->invoices($chip);
    $chipGateway->paymentMethods($chip);
    $chipGateway->defaultPaymentMethod($chip);
    $chipGateway->findPaymentMethod($chip, 'pm_probe');

    $stripe = nativeHookProbe(StripeNativeHookProbe::class);
    $stripeGateway = new StripeGateway([]);
    $stripeGateway->invoices($stripe);
    $stripeGateway->paymentMethods($stripe);
    $stripeGateway->defaultPaymentMethod($stripe);
    $stripeGateway->findPaymentMethod($stripe, 'pm_probe');

    expect($chip->invoiceCalls)->toBe(1)
        ->and($chip->paymentMethodCalls)->toBe(1)
        ->and($chip->defaultMethodCalls)->toBe(1)
        ->and($chip->findMethodCalls)->toBe(1)
        ->and($stripe->invoiceCalls)->toBe(1)
        ->and($stripe->paymentMethodCalls)->toBe(1)
        ->and($stripe->defaultMethodCalls)->toBe(1)
        ->and($stripe->findMethodCalls)->toBe(1);
});

final class StripeOnlyChargeProbe extends User
{
    use StripeBillable;

    public function gatewayId(?string $gateway = null): ?string
    {
        return $this->stripe_id;
    }
}

it('blocks a stripe-provided charge before chip provider io', function (): void {
    config()->set('commerce-support.owner.enabled', false);

    $billable = new StripeOnlyChargeProbe;
    $billable->forceFill([
        'id' => random_int(1000, 9999),
        'name' => 'Stripe Charge Probe',
        'email' => 'stripe-charge-probe@example.com',
        'stripe_id' => 'cus_charge_probe',
    ]);
    $billable->exists = true;

    expect(fn () => (new ChipGateway([]))->charge($billable, 1000, 'pm_probe'))
        ->toThrow(AuthorizationException::class);
});

it('blocks chip payment method writes when the billable mutation resolves to stripe', function (): void {
    config()->set('commerce-support.owner.enabled', false);

    $billable = new StripeOnlyChargeProbe;
    $billable->forceFill([
        'id' => random_int(1000, 9999),
        'name' => 'Stripe Method Probe',
        'email' => 'stripe-method-probe@example.com',
        'stripe_id' => 'cus_method_probe',
    ]);
    $billable->exists = true;

    $method = new ChipPaymentMethod([
        'id' => 'pm_chip_probe',
        'type' => 'Card',
    ], $billable);

    expect(fn () => $method->delete())->toThrow(AuthorizationException::class)
        ->and(fn () => $method->makeDefault())->toThrow(AuthorizationException::class);
});
