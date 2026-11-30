<?php

declare(strict_types=1);

use AIArmada\Checkout\Data\PaymentStatus;
use AIArmada\Checkout\Drivers\TaxAdapter;
use AIArmada\Checkout\Exceptions\MissingPaymentGatewayException;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Runtime\CheckoutTaxContextResolver;
use AIArmada\Checkout\Runtime\PaymentGatewayResolverInterface;
use AIArmada\Checkout\Steps\CreateOrderStep;
use AIArmada\Checkout\Steps\ProcessPaymentStep;
use AIArmada\Commerce\Tests\Fixtures\TaxGeography;
use AIArmada\Customers\Models\Customer;
use AIArmada\Orders\Contracts\OrderMetadataWriter;
use AIArmada\Orders\Contracts\OrderServiceInterface;
use AIArmada\Orders\Data\OrderIntakeData;
use AIArmada\Orders\Models\Order;
use AIArmada\Tax\Actions\InstallCountryTaxAction;
use AIArmada\Tax\Contracts\TaxCalculatorInterface;
use AIArmada\Tax\Contracts\TaxJurisdictionPolicyInterface;
use AIArmada\Tax\Countries\Systems\IndiaTaxSystem;
use AIArmada\Tax\Data\TaxJurisdictionData;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Services\ConfiguredTaxJurisdictionPolicy;
use AIArmada\Tax\Services\RateApplier\StandardRateApplier;
use AIArmada\Tax\Services\TaxCalculator;
use AIArmada\Tax\Services\TaxCountryRegistry;
use AIArmada\Tax\Services\ZoneResolver\AddressZoneResolver;
use AIArmada\Tax\Settings\TaxSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery\MockInterface;

function canonicalCheckoutSession(array $attributes = []): CheckoutSession
{
    return CheckoutSession::forceCreate(array_merge([
        'cart_id' => 'canonical-tax-' . Str::random(8),
        'cart_snapshot' => ['items' => [
            ['id' => 'line-1', 'name' => 'Line', 'quantity' => 1, 'price' => 3000],
        ]],
        'pricing_data' => ['items' => [
            ['item_id' => 'line-1', 'quantity' => 1, 'unit_price' => 3000, 'line_total' => 3000],
        ]],
        'discount_total' => 0,
        'shipping_total' => 0,
        'tax_total' => 0,
        'subtotal' => 3000,
        'grand_total' => 3000,
        'currency' => 'MYR',
    ], $attributes));
}

function canonicalOrderService(): MockInterface
{
    $order = new Order;
    $order->forceFill(['id' => (string) Str::uuid(), 'order_number' => 'ORD-CANONICAL']);

    $service = Mockery::mock(OrderServiceInterface::class);
    $service->shouldReceive('createFromCart')->never();
    $metadataWriter = Mockery::mock(OrderMetadataWriter::class);
    $metadataWriter->shouldReceive('merge')->andReturnNull();
    app()->instance(OrderMetadataWriter::class, $metadataWriter);

    app()->instance(OrderServiceInterface::class, $service);

    return $service;
}

it('caps oversized checkout discounts to the frozen line bases during order creation', function (): void {
    config()->set('checkout.create_order.confirm_payment', false);

    $service = canonicalOrderService();
    $service->shouldReceive('createOrder')
        ->once()
        ->andReturnUsing(function (array $orderData, array $items): OrderIntakeData {
            expect($orderData['subtotal'])->toBe(4000)
                ->and($orderData['discount_total'])->toBe(4200)
                ->and($orderData['grand_total'])->toBe(300)
                ->and(array_column($items, 'discount_amount'))->toBe([4000])
                ->and(array_column($items, 'tax_amount'))->toBe([0]);

            $order = new Order;
            $order->forceFill(['id' => (string) Str::uuid(), 'order_number' => 'ORD-OVERSIZED']);

            return new OrderIntakeData(id: (string) $order->getKey(), orderNumber: $order->order_number, grandTotal: 300, currency: 'MYR', paidTotal: 0);
        });

    $session = canonicalCheckoutSession([
        'pricing_data' => ['items' => [
            ['item_id' => 'line-1', 'quantity' => 1, 'unit_price' => 3000, 'original_unit_price' => 4000, 'line_total' => 3000],
        ]],
        'discount_total' => 3200,
        'shipping_total' => 500,
        'grand_total' => 300,
        'payment_data' => ['status' => PaymentStatus::Completed->value],
        'tax_data' => [
            'lines' => [
                'line-1' => ['discount' => 3000, 'additional_tax' => 0, 'included_tax' => 0],
            ],
            'shipping_additional_tax' => 0,
        ],
    ]);

    expect(app(CreateOrderStep::class)->handle($session)->isSuccessful())->toBeTrue();
});

it('rejects a taxable checkout snapshot without canonical line data before payment', function (): void {
    $session = canonicalCheckoutSession([
        'tax_total' => 600,
        'grand_total' => 3600,
        'payment_data' => ['status' => PaymentStatus::Completed->value],
    ]);

    $resolver = Mockery::mock(PaymentGatewayResolverInterface::class);
    $resolver->shouldReceive('hasGateway')->andReturnTrue();
    $resolver->shouldReceive('getDefaultGateway')->andReturn('chip');

    $errors = (new ProcessPaymentStep($resolver))->validate($session);

    expect($errors)->toHaveKey('tax')
        ->and($errors['tax'])->toContain('canonical line data');
});

it('reports both tax and missing default gateway errors in one validation pass', function (): void {
    $session = canonicalCheckoutSession([
        'tax_total' => 600,
        'grand_total' => 3600,
        'selected_payment_gateway' => null,
    ]);

    $resolver = Mockery::mock(PaymentGatewayResolverInterface::class);
    $resolver->shouldReceive('getDefaultGateway')
        ->once()
        ->andThrow(MissingPaymentGatewayException::noGatewayInstalled());

    $errors = (new ProcessPaymentStep($resolver))->validate($session);

    expect($errors)->toHaveKey('tax')
        ->and($errors['tax'])->toContain('canonical line data')
        ->and($errors['payment_gateway'])->toBe('No payment gateway is available');
});

it('rejects invalid or negative checkout totals before payment', function (): void {
    $session = canonicalCheckoutSession([
        'discount_total' => -1,
    ]);

    $resolver = Mockery::mock(PaymentGatewayResolverInterface::class);
    $resolver->shouldReceive('hasGateway')->andReturnTrue();
    $resolver->shouldReceive('getDefaultGateway')->andReturn('chip');

    $errors = (new ProcessPaymentStep($resolver))->validate($session);

    expect($errors)->toHaveKey('tax')
        ->and($errors['tax'])->toContain('non-negative integer');
});

it('rejects a negative shipping tax snapshot before payment', function (): void {
    $session = canonicalCheckoutSession([
        'tax_total' => 600,
        'grand_total' => 3600,
        'tax_data' => [
            'lines' => [
                'line-1' => ['discount' => 0, 'additional_tax' => 601, 'included_tax' => 0],
            ],
            'shipping_additional_tax' => -1,
        ],
    ]);

    $resolver = Mockery::mock(PaymentGatewayResolverInterface::class);
    $resolver->shouldReceive('hasGateway')->andReturnTrue();
    $resolver->shouldReceive('getDefaultGateway')->andReturn('chip');

    $errors = (new ProcessPaymentStep($resolver))->validate($session);

    expect($errors)->toHaveKey('tax')
        ->and($errors['tax'])->toContain('shipping tax');
});

it('rejects tax lines whose discount does not match the canonical allocation', function (): void {
    canonicalOrderService();

    $session = canonicalCheckoutSession([
        'discount_total' => 1000,
        'grand_total' => 2000,
        'tax_data' => [
            'lines' => [
                'line-1' => ['discount' => 500, 'additional_tax' => 120, 'included_tax' => 0],
            ],
            'shipping_additional_tax' => 0,
        ],
    ]);

    expect(fn () => app(CreateOrderStep::class)->handle($session))
        ->toThrow(InvalidArgumentException::class, 'does not reconcile with checkout discounts');
});

it('does not advertise an exemption when no taxable line was evaluated', function (): void {
    $calculator = Mockery::mock(TaxCalculatorInterface::class);
    $calculator->shouldNotReceive('calculateTax');
    $calculator->shouldNotReceive('calculateShippingTax');
    app()->instance(TaxCalculatorInterface::class, $calculator);

    $session = new CheckoutSession;
    $session->forceFill([
        'discount_total' => 3000,
        'shipping_total' => 0,
        'cart_snapshot' => ['items' => [
            ['id' => 'line-1', 'quantity' => 1, 'price' => 3000],
        ]],
        'pricing_data' => ['items' => [
            ['item_id' => 'line-1', 'quantity' => 1, 'line_total' => 3000],
        ]],
    ]);

    $result = (new TaxAdapter)->calculateTax($session);

    expect($result['exempt'])->toBeFalse()
        ->and($result['taxable_amount'])->toBe(0)
        ->and($result['lines']['line-1']['discount'])->toBe(3000);
});

it('memoizes rates and exemptions across a multi-line tax calculation', function (): void {
    TaxGeography::seed();
    $zone = TaxZone::query()->create([
        'name' => 'Memo Zone',
        'code' => 'MEMO-ZONE',
        'country_id' => TaxGeography::country('MY')->id,
        'is_active' => true,
    ]);

    TaxRate::query()->create([
        'zone_id' => $zone->id,
        'name' => 'Memo Rate',
        'rate' => 600,
        'tax_class' => 'standard',
        'is_active' => true,
    ]);

    app()->instance(TaxJurisdictionPolicyInterface::class, new ConfiguredTaxJurisdictionPolicy);
    app()->instance(TaxCalculatorInterface::class, new TaxCalculator(
        new AddressZoneResolver(enabled: true, addressPriority: 'shipping'),
        new StandardRateApplier,
    ));

    TaxSettings::fake([
        'enabled' => true,
        'defaultTaxRate' => 6.0,
        'defaultTaxName' => 'Tax',
        'pricesIncludeTax' => false,
        'taxBasedOnShippingAddress' => true,
        'digitalGoodsTaxable' => true,
        'shippingTaxable' => true,
        'taxIdLabel' => 'Tax ID',
        'validateTaxIds' => false,
        'requireExemptionCertificate' => false,
    ]);

    $items = [];
    $pricing = [];

    for ($index = 1; $index <= 20; $index++) {
        $items[] = ['id' => 'memo-line-' . $index, 'quantity' => 1, 'price' => 1000];
        $pricing[] = ['item_id' => 'memo-line-' . $index, 'quantity' => 1, 'line_total' => 1000];
    }

    $customer = new Customer;
    $customer->forceFill(['id' => 'memo-customer']);

    $session = new CheckoutSession;
    $session->forceFill([
        'customer_id' => 'memo-customer',
        'shipping_data' => ['country' => 'MY', 'postcode' => '50000'],
        'cart_snapshot' => ['items' => $items],
        'pricing_data' => ['items' => $pricing],
    ]);
    $session->setRelation('customer', $customer);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $result = (new TaxAdapter)->calculateTax($session);

    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    expect($result['total'])->toBe(1200)
        ->and($queries->filter(fn (string $query): bool => str_contains($query, 'tax_rates'))->count())->toBe(1)
        ->and($queries->filter(fn (string $query): bool => str_contains($query, 'tax_exemptions'))->count())->toBe(1)
        ->and($queries->filter(fn (string $query): bool => str_contains($query, 'tax_zones'))->count())->toBe(2);
});

it('preserves layered jurisdiction components in checkout totals and breakdowns', function (): void {
    TaxGeography::seed();
    TaxSettings::fake([
        'enabled' => true,
        'pricesIncludeTax' => false,
        'shippingTaxable' => true,
    ]);
    $base = TaxZone::query()->create(['name' => 'State', 'code' => 'TEST-STATE', 'country_id' => TaxGeography::country('US')->id, 'state_id' => TaxGeography::state('US', 'CA')->id, 'jurisdiction_level' => 'state', 'shipping_taxable' => true]);
    $local = TaxZone::query()->create(['name' => 'County', 'code' => 'TEST-COUNTY', 'country_id' => TaxGeography::country('US')->id, 'state_id' => TaxGeography::state('US', 'CA')->id, 'jurisdiction_level' => 'county', 'is_additive' => true, 'requires_jurisdiction_confirmation' => true, 'shipping_taxable' => true]);
    TaxRate::query()->create(['zone_id' => $base->id, 'name' => 'State tax', 'rate' => 500]);
    TaxRate::query()->create(['zone_id' => $local->id, 'name' => 'County tax', 'rate' => 100]);

    app()->instance(TaxJurisdictionPolicyInterface::class, new class implements TaxJurisdictionPolicyInterface
    {
        public function select(array $candidates, string $taxClass, array $context): array
        {
            return array_map(static fn (TaxJurisdictionData $zone): string => $zone->id, $candidates);
        }
    });

    app()->instance(TaxCalculatorInterface::class, new TaxCalculator(
        new AddressZoneResolver(enabled: true, addressPriority: 'shipping'),
        new StandardRateApplier,
    ));

    $session = canonicalCheckoutSession(['currency' => 'USD', 'shipping_data' => ['country' => 'US', 'state' => 'CA'], 'shipping_total' => 1000]);
    $result = (new TaxAdapter)->calculateTax($session);

    expect($result['total'])->toBe(240)
        ->and($result['shipping_additional_tax'])->toBe(60)
        ->and($result['lines']['line-1']['additional_tax'])->toBe(180)
        ->and($result['rate'])->toBe(6.0)
        ->and(array_unique(array_column($result['breakdown'], 'zone_code')))->toContain('TEST-STATE', 'TEST-COUNTY');
});

it('integrates trusted per-supply tax sourcing and shipping classes without trusting checkout snapshots', function (): void {
    TaxGeography::seed();
    config(['tax.countries.systems' => [IndiaTaxSystem::class]]);
    app()->forgetInstance(TaxCountryRegistry::class);
    app()->instance(TaxCountryRegistry::class, app(TaxCountryRegistry::class));
    TaxSettings::fake([
        'enabled' => true,
        'pricesIncludeTax' => false,
        'shippingTaxable' => true,
    ]);
    app()->instance(TaxJurisdictionPolicyInterface::class, new ConfiguredTaxJurisdictionPolicy);
    app()->instance(TaxCalculatorInterface::class, new TaxCalculator(
        new AddressZoneResolver(enabled: true, addressPriority: 'shipping'),
        new StandardRateApplier,
    ));
    app(InstallCountryTaxAction::class)->execute('IN');

    app()->instance(CheckoutTaxContextResolver::class, new class implements CheckoutTaxContextResolver
    {
        public function resolve(CheckoutSession $session, ?string $lineId): array
        {
            return [
                'supplier_tax_address' => ['country' => 'IN', 'state' => 'MH'],
                'tax_address' => ['country' => 'IN', 'state' => 'DL'],
                'india_domestic_supply_confirmed' => true,
                'tax_class' => 'inter-state-standard',
                'shipping_tax_class' => 'inter-state-reduced',
                'prices_include_tax' => false,
                'currency' => 'USD',
            ];
        }
    });

    $session = canonicalCheckoutSession([
        'currency' => 'INR',
        'shipping_data' => ['country' => 'IN', 'state' => 'MH'],
        'shipping_total' => 1000,
        'cart_snapshot' => ['items' => [
            ['id' => 'line-1', 'name' => 'Line', 'quantity' => 1, 'price' => 3000, 'tax_class' => 'standard'],
        ]],
    ]);

    $result = app(TaxAdapter::class)->calculateTax($session);

    expect($result['total'])->toBe(590)
        ->and($result['shipping_additional_tax'])->toBe(50)
        ->and($result['lines']['line-1']['additional_tax'])->toBe(540)
        ->and(array_column($result['breakdown'], 'name'))->toBe(['IGST', 'IGST']);
});
