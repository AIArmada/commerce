<?php

declare(strict_types=1);

use AIArmada\Cart\Cart;
use AIArmada\Cart\Services\CartConditionResolver;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\Checkout\Drivers\VouchersAdapter;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Models\Order;
use AIArmada\Vouchers\Conditions\VoucherCondition;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Features\CartIntegration\EntryPoints\CartWithVouchers;
use AIArmada\Vouchers\Features\Lifecycle\Actions\CreateVoucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use AIArmada\Vouchers\Features\Lifecycle\Support\VoucherInputValidator;
use AIArmada\Vouchers\Runtime\VoucherServiceInterface;
use AIArmada\Vouchers\Services\VoucherService;
use AIArmada\Vouchers\Stacking\StackingContext;
use AIArmada\Vouchers\Stacking\StackingPolicy;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('redeems the final allowed use of a global voucher under a tenant context', function (): void {
    config([
        'vouchers.owner.enabled' => true,
        'vouchers.owner.include_global' => true,
        'vouchers.owner.auto_assign_on_create' => true,
        'orders.owner.enabled' => false,
    ]);

    $tenant = User::query()->create([
        'name' => 'Tenant Owner',
        'email' => 'voucher-tenant-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);
    $globalVoucher = OwnerContext::withOwner(null, fn (): Voucher => Voucher::query()->create([
        'code' => 'GLOBAL-FINAL',
        'name' => 'Global Final',
        'type' => VoucherType::Fixed,
        'value' => 100,
        'currency' => 'USD',
        'status' => 'active',
        'usage_limit' => 1,
    ]));
    $order = Order::factory()->create([
        'currency' => 'USD',
        'subtotal' => 1000,
        'discount_total' => 100,
        'grand_total' => 900,
    ]);
    DB::table($order->getTable())->where('id', $order->getKey())->update([
        'owner_type' => $tenant->getMorphClass(),
        'owner_id' => (string) $tenant->getKey(),
    ]);
    $order->refresh();

    OwnerContext::withOwner($tenant, function () use ($globalVoucher, $order, $tenant): void {
        app(VoucherService::class)->redeem(
            $globalVoucher->code,
            (string) $order->getKey(),
            100,
            'USD',
            $globalVoucher->id,
        );

        expect(OwnerContext::resolve()?->is($tenant))->toBeTrue();
    });

    expect(VoucherUsage::query()->where('voucher_id', $globalVoucher->id)->count())->toBe(1)
        ->and($globalVoucher->fresh()->status->getValue())->toBe('depleted');
});

it('computes cart voucher discounts from the raw subtotal', function (): void {
    config()->set('cart.money.default_currency', 'MYR');
    Config::set('vouchers.stacking.mode', 'sequential');
    Config::set('vouchers.stacking.rules', []);

    $cart = new Cart(
        storage: new InMemoryStorage,
        identifier: 'voucher-raw-subtotal-' . uniqid(),
        events: null,
        instanceName: 'default',
        eventsEnabled: false,
        conditionResolver: new CartConditionResolver,
    );
    $cart->add([
        'id' => 'raw-subtotal-item',
        'name' => 'Item',
        'price' => 10000,
        'quantity' => 1,
        'attributes' => [],
    ]);
    $wrapper = new CartWithVouchers($cart);

    Voucher::query()->create([
        'code' => 'PCT10RAW',
        'name' => 'Raw Percentage',
        'type' => 'percentage',
        'value' => 1000,
        'currency' => 'MYR',
        'status' => 'active',
    ]);
    $wrapper->applyVoucher('pct10raw');

    expect($wrapper->getVoucherDiscount())->toBe(1000.0);
});

it('records allocated discounts for compound and targeted voucher redemptions', function (): void {
    config(['vouchers.owner.enabled' => false, 'orders.owner.enabled' => false]);

    $compound = Voucher::query()->create([
        'code' => 'BOGO-REDEEM',
        'name' => 'Bogo Redeem',
        'type' => VoucherType::BuyXGetY,
        'value' => 0,
        'currency' => 'USD',
        'status' => 'active',
    ]);
    $compoundOrder = Order::factory()->create([
        'currency' => 'USD',
        'subtotal' => 6000,
        'discount_total' => 2000,
        'grand_total' => 4000,
        'metadata' => [
            'discount_data' => [
                'allocations' => [[
                    'provider_key' => 'vouchers',
                    'code' => 'BOGO-REDEEM',
                    'requested_amount' => 2000,
                    'meta' => ['voucher_id' => $compound->id],
                ]],
            ],
        ],
    ]);

    app(VoucherService::class)->redeem($compound->code, (string) $compoundOrder->getKey());

    expect(VoucherUsage::query()->where('voucher_id', $compound->id)->sole()->discount_amount)->toBe(2000);

    $targeted = Voucher::query()->create([
        'code' => 'TARGETED-PCT',
        'name' => 'Targeted Percent',
        'type' => VoucherType::Percentage,
        'value' => 1000,
        'currency' => 'USD',
        'status' => 'active',
        'target_definition' => [
            'scope' => 'items',
            'selector' => ['type' => 'sku', 'value' => 'SKU-1'],
            'phase' => 'item_discount',
            'application' => 'per_item',
        ],
    ]);
    $targetedOrder = Order::factory()->create([
        'currency' => 'USD',
        'subtotal' => 10000,
        'discount_total' => 500,
        'grand_total' => 9500,
    ]);

    app(VoucherService::class)->redeem($targeted->code, (string) $targetedOrder->getKey());

    expect(VoucherUsage::query()->where('voucher_id', $targeted->id)->sole()->discount_amount)->toBe(500);
});

it('passes allocated voucher amounts and currency through adapter redemption', function (): void {
    $service = Mockery::mock(VoucherServiceInterface::class);
    $service->shouldReceive('redeem')
        ->once()
        ->with('CODE', 'order-id', 300, 'USD');
    app()->instance(VoucherServiceInterface::class, $service);

    (new VouchersAdapter)->redeemVouchers(['CODE'], 'order-id', ['CODE' => 300], 'USD');
});

it('honors persisted exclusion groups and stacking priorities', function (): void {
    $low = app(CreateVoucher::class)->handle([
        'code' => 'PERSIST-LOW',
        'name' => 'Persisted Low',
        'type' => VoucherType::Fixed,
        'value' => 100,
        'currency' => 'USD',
        'status' => 'active',
        'exclusion_groups' => ['flash'],
        'stacking_priority' => 200,
    ]);
    $high = app(CreateVoucher::class)->handle([
        'code' => 'PERSIST-HIGH',
        'name' => 'Persisted High',
        'type' => VoucherType::Fixed,
        'value' => 100,
        'currency' => 'USD',
        'status' => 'active',
        'exclusion_groups' => ['flash'],
        'stacking_priority' => 10,
    ]);

    $lowCondition = new VoucherCondition($low);
    $highCondition = new VoucherCondition($high);
    $cart = new Cart(new InMemoryStorage, 'persisted-stacking-' . uniqid(), events: null);

    $policy = new StackingPolicy(rules: [
        ['type' => 'mutual_exclusion', 'groups' => ['flash']],
    ]);

    expect($policy->canAdd($highCondition, collect([$lowCondition]), StackingContext::fromCart($cart))->isDenied())->toBeTrue();

    $ordered = (new StackingPolicy)->getApplicationOrder(collect([$lowCondition, $highCondition]), StackingContext::fromCart($cart));

    expect($ordered->first()->getVoucherCode())->toBe('PERSIST-HIGH');
});

it('rejects tiered vouchers configured without highest-only selection', function (): void {
    $validator = app(VoucherInputValidator::class);

    expect(fn () => $validator->validate([
        'code' => 'TIERED-INVALID',
        'type' => VoucherType::Tiered,
        'value' => 0,
        'value_config' => [
            'tiers' => [['min_value' => 1000, 'discount' => '-5%', 'label' => 'Tier']],
            'apply_highest_only' => false,
        ],
    ]))->toThrow(ValidationException::class);

    expect(fn () => $validator->validate([
        'code' => 'TIERED-VALID',
        'type' => VoucherType::Tiered,
        'value' => 0,
        'value_config' => [
            'tiers' => [['min_value' => 1000, 'discount' => '-5%', 'label' => 'Tier']],
            'apply_highest_only' => true,
        ],
    ]))->not->toThrow(ValidationException::class);
});
