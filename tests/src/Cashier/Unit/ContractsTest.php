<?php

declare(strict_types=1);

use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\Cashier\Contracts\CheckoutBuilderContract;
use AIArmada\Cashier\Contracts\CheckoutContract;
use AIArmada\Cashier\Contracts\CustomerContract;
use AIArmada\Cashier\Contracts\GatewayContract;
use AIArmada\Cashier\Contracts\InvoiceContract;
use AIArmada\Cashier\Contracts\InvoiceLineItemContract;
use AIArmada\Cashier\Contracts\PaymentContract;
use AIArmada\Cashier\Contracts\PaymentMethodContract;
use AIArmada\Cashier\Contracts\SubscriptionBuilderContract;
use AIArmada\Cashier\Contracts\SubscriptionContract;
use AIArmada\Cashier\Contracts\SubscriptionItemContract;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;

uses(CashierTestCase::class);

describe('Contracts', function (): void {
    describe('GatewayContract', function (): void {
        it('is an interface and defines required methods', function (): void {
            $reflection = new ReflectionClass(GatewayContract::class);
            expect($reflection->isInterface())->toBeTrue();
            $methods = array_map(fn ($m) => $m->getName(), $reflection->getMethods());

            expect($methods)->toContain('name')
                ->and($methods)->toContain('displayName')
                ->and($methods)->toContain('isAvailable')
                ->and($methods)->toContain('currency')
                ->and($methods)->toContain('customer')
                ->and($methods)->toContain('newSubscription')
                ->and($methods)->toContain('checkout');
        });
    });

    describe('BillableContract', function (): void {
        it('is an interface and defines required methods', function (): void {
            $reflection = new ReflectionClass(BillableContract::class);
            expect($reflection->isInterface())->toBeTrue();
            $methods = array_map(fn ($m) => $m->getName(), $reflection->getMethods());

            expect($methods)->toContain('gateway')
                ->and($methods)->toContain('preferredGateway')
                ->and($methods)->toContain('setPreferredGateway')
                ->and($methods)->toContain('gatewayId')
                ->and($methods)->toContain('createOrGetCustomer')
                ->and($methods)->toContain('syncCustomer')
                ->and($methods)->toContain('chargeWithGateway')
                ->and($methods)->toContain('newGatewaySubscription')
                ->and($methods)->toContain('allGatewaySubscriptions')
                ->and($methods)->toContain('gatewayPaymentMethods')
                ->and($methods)->toContain('allGatewayInvoices')
                ->and($methods)->toContain('allSubscriptions')
                ->and($methods)->toContain('onGenericTrial')
                ->and($methods)->not->toContain('asStripeCustomer', 'createOrGetChipCustomer', 'stripeId');
        });
    });

    describe('CustomerContract', function (): void {
        it('exists and is an interface', function (): void {
            expect(interface_exists(CustomerContract::class))->toBeTrue();
        });
    });

    describe('SubscriptionContract', function (): void {
        it('is an interface and defines required methods', function (): void {
            $reflection = new ReflectionClass(SubscriptionContract::class);
            expect($reflection->isInterface())->toBeTrue();
            $methods = array_map(fn ($m) => $m->getName(), $reflection->getMethods());

            expect($methods)->toContain('id')
                ->and($methods)->toContain('gatewayId')
                ->and($methods)->toContain('gateway')
                ->and($methods)->toContain('valid')
                ->and($methods)->toContain('active')
                ->and($methods)->toContain('onTrial')
                ->and($methods)->toContain('canceled')
                ->and($methods)->toContain('onGracePeriod')
                ->and($methods)->toContain('ended')
                ->and($methods)->toContain('cancel')
                ->and($methods)->toContain('cancelNow')
                ->and($methods)->toContain('resume')
                ->and($methods)->toContain('items')
                ->and($methods)->toContain('owner');
        });
    });

    describe('SubscriptionBuilderContract', function (): void {
        it('is an interface and defines fluent builder methods', function (): void {
            $reflection = new ReflectionClass(SubscriptionBuilderContract::class);
            expect($reflection->isInterface())->toBeTrue();
            $methods = array_map(fn ($m) => $m->getName(), $reflection->getMethods());

            expect($methods)->toContain('price')
                ->and($methods)->toContain('quantity')
                ->and($methods)->toContain('trialDays')
                ->and($methods)->toContain('trialUntil')
                ->and($methods)->toContain('skipTrial')
                ->and($methods)->toContain('create');
        });
    });

    describe('SubscriptionItemContract', function (): void {
        it('is an interface and defines required methods', function (): void {
            $reflection = new ReflectionClass(SubscriptionItemContract::class);
            expect($reflection->isInterface())->toBeTrue();
            $methods = array_map(fn ($m) => $m->getName(), $reflection->getMethods());

            expect($methods)->toContain('id')
                ->and($methods)->toContain('gatewayId')
                ->and($methods)->toContain('gateway')
                ->and($methods)->toContain('quantity')
                ->and($methods)->toContain('incrementQuantity')
                ->and($methods)->toContain('decrementQuantity')
                ->and($methods)->toContain('updateQuantity')
                ->and($methods)->toContain('swap')
                ->and($methods)->toContain('asGatewayItem');
        });
    });

    describe('PaymentContract', function (): void {
        it('is an interface and defines required methods', function (): void {
            $reflection = new ReflectionClass(PaymentContract::class);
            expect($reflection->isInterface())->toBeTrue();
            $methods = array_map(fn ($m) => $m->getName(), $reflection->getMethods());

            expect($methods)->toContain('id')
                ->and($methods)->toContain('rawAmount')
                ->and($methods)->toContain('currency')
                ->and($methods)->toContain('status')
                ->and($methods)->toContain('isSucceeded')
                ->and($methods)->toContain('isFailed')
                ->and($methods)->toContain('requiresAction');
        });
    });

    describe('PaymentMethodContract', function (): void {
        it('is an interface and defines required methods', function (): void {
            $reflection = new ReflectionClass(PaymentMethodContract::class);
            expect($reflection->isInterface())->toBeTrue();
            $methods = array_map(fn ($m) => $m->getName(), $reflection->getMethods());

            expect($methods)->toContain('id')
                ->and($methods)->toContain('type')
                ->and($methods)->toContain('delete');
        });
    });

    describe('InvoiceContract', function (): void {
        it('exposes URLs rather than transport-specific responses', function (): void {
            expect(method_exists(InvoiceContract::class, 'pdfUrl'))->toBeTrue()
                ->and(method_exists(InvoiceContract::class, 'hostedUrl'))->toBeTrue()
                ->and(method_exists(InvoiceContract::class, 'download'))->toBeFalse()
                ->and(method_exists(InvoiceContract::class, 'view'))->toBeFalse();
        });

        it('is an interface and defines required methods', function (): void {
            $reflection = new ReflectionClass(InvoiceContract::class);
            expect($reflection->isInterface())->toBeTrue();
            $methods = array_map(fn ($m) => $m->getName(), $reflection->getMethods());

            expect($methods)->toContain('id')
                ->and($methods)->toContain('number')
                ->and($methods)->toContain('rawTotal')
                ->and($methods)->toContain('rawSubtotal')
                ->and($methods)->toContain('rawTax')
                ->and($methods)->toContain('currency')
                ->and($methods)->toContain('date')
                ->and($methods)->toContain('items');
        });
    });

    describe('InvoiceLineItemContract', function (): void {
        it('is an interface and defines required methods', function (): void {
            $reflection = new ReflectionClass(InvoiceLineItemContract::class);
            expect($reflection->isInterface())->toBeTrue();
            $methods = array_map(fn ($m) => $m->getName(), $reflection->getMethods());

            expect($methods)->toContain('id')
                ->and($methods)->toContain('description')
                ->and($methods)->toContain('quantity')
                ->and($methods)->toContain('rawUnitAmount')
                ->and($methods)->toContain('rawTotal');
        });
    });

    describe('CheckoutContract', function (): void {
        it('is an interface and defines required methods', function (): void {
            $reflection = new ReflectionClass(CheckoutContract::class);
            expect($reflection->isInterface())->toBeTrue();
            $methods = array_map(fn ($m) => $m->getName(), $reflection->getMethods());

            expect($methods)->toContain('id')
                ->and($methods)->toContain('url')
                ->and($methods)->toContain('status')
                ->and($methods)->toContain('isComplete')
                ->and($methods)->toContain('isSuccessful')
                ->and($methods)->toContain('isExpired');
        });
    });

    describe('CheckoutBuilderContract', function (): void {
        it('is an interface and defines fluent builder methods', function (): void {
            $reflection = new ReflectionClass(CheckoutBuilderContract::class);
            expect($reflection->isInterface())->toBeTrue();
            $methods = array_map(fn ($m) => $m->getName(), $reflection->getMethods());

            expect($methods)->toContain('prices')
                ->and($methods)->toContain('successUrl')
                ->and($methods)->toContain('cancelUrl')
                ->and($methods)->toContain('metadata')
                ->and($methods)->toContain('create');
        });
    });

    describe('boundary types', function (): void {
        it('exposes plain arrays and immutable dates without framework runtime types', function (): void {
            $returnType = static function (string $contract, string $method): ?string {
                $type = (new ReflectionMethod($contract, $method))->getReturnType();

                return $type instanceof ReflectionNamedType ? $type->getName() : null;
            };
            $parameterType = static function (string $contract, string $method, int $position): ?string {
                $type = (new ReflectionMethod($contract, $method))->getParameters()[$position]->getType();

                return $type instanceof ReflectionNamedType ? $type->getName() : null;
            };

            expect($returnType(BillableContract::class, 'allGatewaySubscriptions'))->toBe('array')
                ->and($returnType(BillableContract::class, 'gatewaySubscriptions'))->toBe('array')
                ->and($returnType(BillableContract::class, 'allGatewayPaymentMethods'))->toBe('array')
                ->and($returnType(BillableContract::class, 'gatewayPaymentMethods'))->toBe('array')
                ->and($returnType(BillableContract::class, 'allGatewayInvoices'))->toBe('array')
                ->and($returnType(BillableContract::class, 'gatewayInvoices'))->toBe('array')
                ->and($returnType(BillableContract::class, 'allSubscriptions'))->toBe('array')
                ->and($returnType(GatewayContract::class, 'subscriptions'))->toBe('array')
                ->and($returnType(GatewayContract::class, 'paymentMethods'))->toBe('array')
                ->and($returnType(GatewayContract::class, 'invoices'))->toBe('array')
                ->and($parameterType(GatewayContract::class, 'handleWebhook', 1))->toBe('array')
                ->and($parameterType(GatewayContract::class, 'verifyWebhookSignature', 1))->toBe('array')
                ->and($returnType(InvoiceContract::class, 'date'))->toBe('Carbon\\CarbonImmutable')
                ->and($returnType(InvoiceContract::class, 'dueDate'))->toBe('Carbon\\CarbonImmutable')
                ->and($returnType(InvoiceContract::class, 'items'))->toBe('array')
                ->and($returnType(SubscriptionContract::class, 'trialEndsAt'))->toBe('Carbon\\CarbonImmutable')
                ->and($returnType(SubscriptionContract::class, 'endsAt'))->toBe('Carbon\\CarbonImmutable')
                ->and($returnType(SubscriptionContract::class, 'currentPeriodStart'))->toBe('Carbon\\CarbonImmutable')
                ->and($returnType(SubscriptionContract::class, 'currentPeriodEnd'))->toBe('Carbon\\CarbonImmutable')
                ->and($returnType(SubscriptionContract::class, 'items'))->toBe('array')
                ->and($parameterType(SubscriptionBuilderContract::class, 'trialUntil', 0))->toBe('Carbon\\CarbonImmutable')
                ->and($parameterType(SubscriptionBuilderContract::class, 'anchorBillingCycleOn', 0))->toBe('Carbon\\CarbonImmutable')
                ->and($returnType(SubscriptionBuilderContract::class, 'getTrialEnd'))->toBe('Carbon\\CarbonImmutable')
                ->and((new ReflectionClass(InvoiceContract::class))->getInterfaceNames())->not->toContain('Illuminate\\Contracts\\Support\\Arrayable')
                ->and((new ReflectionClass(PaymentContract::class))->getInterfaceNames())->not->toContain('Illuminate\\Contracts\\Support\\Jsonable')
                ->and((new ReflectionClass(SubscriptionContract::class))->getInterfaceNames())->not->toContain('Illuminate\\Contracts\\Support\\Arrayable');
        });
    });
});
