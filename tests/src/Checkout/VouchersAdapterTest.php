<?php

declare(strict_types=1);

use AIArmada\Cart\Facades\Cart;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Checkout\Data\DiscountCommitment;
use AIArmada\Checkout\Data\DiscountProposal;
use AIArmada\Checkout\Drivers\VouchersAdapter;
use AIArmada\Checkout\EntryPoints\Jobs\RedeemCheckoutVouchersJob;
use AIArmada\Checkout\EntryPoints\Listeners\RedeemVouchersOnCheckoutCompleted;
use AIArmada\Checkout\Events\CheckoutCompleted;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\States\Completed;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use AIArmada\Orders\Models\Order;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherStatus;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Data\VoucherValidationResult;
use AIArmada\Vouchers\Events\VoucherApplied;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Runtime\VoucherServiceInterface;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Mockery\Expectation;

use function Pest\Laravel\mock;

it('normalizes voucher validation results', function (): void {
    $session = new CheckoutSession;
    $session->id = 'session-1';
    $session->subtotal = 1200;
    $session->currency = 'MYR';

    $adapter = new VouchersAdapter;

    if (! interface_exists(VoucherServiceInterface::class)) {
        $result = $adapter->validateVoucher('CODE', $session);

        expect($result['valid'])->toBeFalse()
            ->and($result['message'])->toBe('Vouchers not available')
            ->and($result['voucher'])->toBeNull();

        return;
    }

    $status = VoucherStatus::Active;

    $voucherData = new VoucherData(
        id: 'voucher-1',
        code: 'CODE',
        name: 'Test Voucher',
        description: null,
        type: VoucherType::Fixed,
        value: 500,
        valueConfig: null,
        creditDestination: null,
        creditDelayHours: 0,
        currency: 'MYR',
        minCartValue: null,
        maxDiscount: null,
        usageLimit: null,
        usageLimitPerUser: null,
        allowsManualRedemption: false,
        ownerId: null,
        ownerType: null,
        startsAt: null,
        expiresAt: null,
        status: $status,
        targetDefinition: null,
        metadata: null,
    );

    $service = mock(VoucherServiceInterface::class);
    /** @var Expectation $validateExpectation */
    $validateExpectation = $service->shouldReceive('validate');
    $validateExpectation->once()
        ->andReturn(VoucherValidationResult::valid(['voucher' => $voucherData->toArray()]));
    $service->shouldNotReceive('find');

    app()->instance(VoucherServiceInterface::class, $service);

    $result = $adapter->validateVoucher('CODE', $session);

    expect($result['valid'])->toBeTrue()
        ->and($result['message'])->toBeNull()
        ->and($result['voucher'])->toBeArray()
        ->and($result['voucher']['code'])->toBe('CODE')
        ->and($result['voucher']['type'])->toBe('fixed');
});

it('applies a promo_code when it resolves to a voucher', function (): void {
    Cart::clear();
    Cart::clearConditions();
    Cart::clearMetadata();
    Cart::clearVouchers();

    Cart::add('sku-unified-voucher', 'Unified Voucher Product', 10000, 1, ['sku' => 'UNIFIED-001']);

    Voucher::query()->create([
        'code' => 'PROMO10',
        'name' => 'Promo Voucher',
        'type' => VoucherType::Percentage,
        'value' => 1000,
        'currency' => 'USD',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addDay(),
    ]);

    $session = new CheckoutSession;
    $session->id = 'session-unified-voucher';
    $session->cart_id = (string) Cart::getId();
    $session->subtotal = 10000;
    $session->currency = 'USD';
    $session->billing_data = ['metadata' => ['promo_code' => 'PROMO10']];
    $session->cart_snapshot = ['metadata' => []];

    $result = (new VouchersAdapter)->applyVouchers($session, []);

    expect($result['discount'])->toBe(1000)
        ->and($result['applied'])->toHaveCount(1)
        ->and($result['applied'][0])->toMatchArray([
            'code' => 'PROMO10',
            'type' => 'percentage',
            'discount' => 1000,
            'promotion_id' => null,
        ]);
});

it('calculates buy x get y voucher discounts against the live cart', function (): void {
    Cart::clear();
    Cart::clearConditions();
    Cart::clearMetadata();
    Cart::clearVouchers();

    Cart::add('SHIRT-001', 'Shirt', 2000, 3, ['sku' => 'SHIRT-001']);

    Voucher::query()->create([
        'code' => 'BOGO2GET1',
        'name' => 'Buy 2 Get 1 Free',
        'type' => VoucherType::BuyXGetY,
        'value' => 0,
        'value_config' => [
            'buy' => [
                'quantity' => 2,
                'product_matcher' => ['type' => 'sku', 'skus' => ['SHIRT-001']],
            ],
            'get' => [
                'quantity' => 1,
                'discount' => '100%',
                'selection' => 'cheapest',
                'product_matcher' => ['type' => 'same_as_buy'],
            ],
        ],
        'currency' => 'USD',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addDay(),
    ]);

    $session = new CheckoutSession;
    $session->id = 'session-bogo-voucher';
    $session->cart_id = (string) Cart::getId();
    $session->subtotal = 6000;
    $session->currency = 'USD';
    $session->billing_data = [];
    $session->cart_snapshot = ['metadata' => []];

    $result = (new VouchersAdapter)->applyVouchers($session, ['BOGO2GET1']);

    expect($result['discount'])->toBe(2000)
        ->and($result['applied'])->toHaveCount(1)
        ->and($result['applied'][0])->toMatchArray([
            'code' => 'BOGO2GET1',
            'type' => 'buy_x_get_y',
            'discount' => 2000,
        ]);
});

it('dispatches voucher applied events for live cart checkout voucher applications', function (): void {
    Cart::clear();
    Cart::clearConditions();
    Cart::clearMetadata();
    Cart::clearVouchers();

    Cart::add('sku-event-voucher', 'Event Voucher Product', 10000, 1, ['sku' => 'EVENT-001']);

    Voucher::query()->create([
        'code' => 'EVENT10',
        'name' => 'Event Voucher',
        'type' => VoucherType::Percentage,
        'value' => 1000,
        'currency' => 'USD',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addDay(),
    ]);

    $session = new CheckoutSession;
    $session->id = 'session-event-voucher';
    $session->cart_id = 'cart-live-event-voucher';
    $session->subtotal = 10000;
    $session->currency = 'USD';
    $session->billing_data = [];
    $session->cart_snapshot = ['metadata' => []];

    $liveCart = app('cart')->getCurrentCart();
    $cartManager = mock(CartManagerInterface::class);
    $cartManager->shouldReceive('getById')
        ->once()
        ->with('cart-live-event-voucher')
        ->andReturn($liveCart);

    Event::fake([VoucherApplied::class]);

    $result = (new VouchersAdapter)->applyVouchers($session, ['EVENT10']);

    expect($result['discount'])->toBe(1000);

    Event::assertDispatched(
        VoucherApplied::class,
        fn (VoucherApplied $event): bool => $event->cart->getIdentifier() === $liveCart->getIdentifier()
            && $event->voucher->code === 'EVENT10',
    );
});

it('reuses validated voucher evidence when committing without dispatching during evaluation', function (): void {
    Cart::clear();
    Cart::clearConditions();
    Cart::clearMetadata();
    Cart::clearVouchers();

    Cart::add('sku-evaluate-voucher', 'Evaluate Voucher Product', 10000, 1, ['sku' => 'EVALUATE-001']);

    $voucher = Voucher::query()->create([
        'code' => 'EVALUATE10',
        'name' => 'Evaluate Voucher',
        'type' => VoucherType::Percentage,
        'value' => 1000,
        'currency' => 'USD',
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'expires_at' => now()->addDay(),
    ]);

    $session = new CheckoutSession;
    $session->id = 'session-evaluate-voucher';
    $session->cart_id = 'cart-evaluate-voucher';
    $session->subtotal = 10000;
    $session->currency = 'USD';
    $session->billing_data = [];
    $session->cart_snapshot = ['metadata' => []];

    $liveCart = app('cart')->getCurrentCart();
    $cartManager = mock(CartManagerInterface::class);
    $cartManager->shouldReceive('getById')
        ->twice()
        ->with('cart-evaluate-voucher')
        ->andReturn($liveCart);

    Event::fake([VoucherApplied::class]);

    $adapter = new VouchersAdapter;
    $result = $adapter->evaluate($session, ['voucher_codes' => ['EVALUATE10']]);

    expect($result)->toHaveCount(1);
    Event::assertNotDispatched(VoucherApplied::class);

    $service = mock(VoucherServiceInterface::class);
    $service->shouldNotReceive('find');
    $service->shouldReceive('reserve')->once()->with('EVALUATE10', $session->id, $voucher->id);
    app()->instance(VoucherServiceInterface::class, $service);

    $commitments = $adapter->commit($session, [$result[0]->withAllocatedAmount(500)]);

    expect($commitments)->toHaveCount(1)
        ->and(array_values($commitments)[0]->appliedAmount)->toBe(500)
        ->and($result[0]->toArray()['meta'])->not->toHaveKey('voucher');
    Event::assertDispatched(VoucherApplied::class, fn (VoucherApplied $event): bool => $event->voucher->id === $voucher->id);
});

it('reserves and redeems the committed voucher identity when a tenant shadows a global code', function (): void {
    config()->set('checkout.owner.enabled', true);
    config()->set('checkout.owner.include_global', true);
    config()->set('vouchers.owner.enabled', true);
    config()->set('vouchers.owner.include_global', true);
    Bus::fake([RedeemCheckoutVouchersJob::class]);

    $owner = User::query()->create([
        'name' => 'Checkout Voucher Identity Owner',
        'email' => 'checkout-voucher-identity@example.com',
        'password' => 'secret',
    ]);

    $attributes = [
        'code' => 'CHECKOUT-IDENTITY',
        'name' => 'Checkout Identity',
        'type' => VoucherType::Fixed,
        'value' => 100,
        'currency' => 'MYR',
        'status' => 'active',
    ];

    $global = OwnerContext::withOwner(null, static fn (): Voucher => Voucher::query()->create($attributes));
    $owned = OwnerContext::withOwner($owner, static fn (): Voucher => Voucher::query()->create($attributes));

    $session = OwnerContext::withOwner($owner, function () use ($global, $owned, $owner): CheckoutSession {
        $order = Order::factory()->create(['currency' => 'MYR']);
        $session = CheckoutSession::forceCreate([
            'cart_id' => '01920000-0000-7000-8000-000000000801',
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
            'order_id' => $order->getKey(),
            'currency' => 'MYR',
            'subtotal' => 1000,
            'status' => Completed::class,
        ]);

        $adapter = new VouchersAdapter;
        $commitments = $adapter->commit($session, [
            new DiscountProposal(
                'vouchers',
                'voucher:CHECKOUT-IDENTITY',
                100,
                code: 'CHECKOUT-IDENTITY',
                meta: ['voucher_id' => $global->id],
                providerContext: ['voucher' => app(VoucherServiceInterface::class)->find('CHECKOUT-IDENTITY', $global->id)],
            ),
        ]);

        $ownerKey = OwnerScopeKey::forOwner($owner);

        expect(Cache::get("voucher_reservation:{$ownerKey}:{$global->id}:{$session->id}"))->toBeArray()
            ->and(Cache::get("voucher_reservation:{$ownerKey}:{$owned->id}:{$session->id}"))->toBeNull();

        $session->discount_data = ['commitments' => array_map(static fn ($commitment): array => $commitment->toArray(), $commitments)];
        $session->save();
        app(RedeemVouchersOnCheckoutCompleted::class)->handle(new CheckoutCompleted($session));

        return $session;
    });

    $job = Bus::dispatched(RedeemCheckoutVouchersJob::class)->sole();
    expect($job->afterCommit)->toBeTrue()
        ->and($job->sessionId)->toBe($session->id)
        ->and($job->ownerId)->toBe($owner->getKey());

    $resolver = mock(OwnerResolverInterface::class);
    $resolver->shouldReceive('resolve')->andReturnNull();
    app()->instance(OwnerResolverInterface::class, $resolver);

    OwnerContext::flushState();
    expect(OwnerContext::hasOverride())->toBeFalse()
        ->and(OwnerContext::resolve())->toBeNull();

    (new RedeemCheckoutVouchersJob(sessionId: $session->id, ownerIsGlobal: true))->handle();

    OwnerContext::withOwner($owner, function () use ($global, $owner, $session): void {
        $ownerKey = OwnerScopeKey::forOwner($owner);
        expect($global->usages()->count())->toBe(0)
            ->and(Cache::get("voucher_reservation:{$ownerKey}:{$global->id}:{$session->id}"))->toBeArray();
    });

    $restored = unserialize(serialize($job));
    $restored->handle();
    $restored->handle();

    expect(OwnerContext::hasOverride())->toBeFalse()
        ->and(OwnerContext::resolve())->toBeNull();

    OwnerContext::withOwner($owner, function () use ($global, $owned, $owner, $session): void {
        $ownerKey = OwnerScopeKey::forOwner($owner);
        expect($global->usages()->count())->toBe(1)
            ->and($owned->usages()->count())->toBe(0)
            ->and(Cache::get("voucher_reservation:{$ownerKey}:{$global->id}:{$session->id}"))->toBeNull();
    });
});

it('applies a free shipping voucher even though its monetary discount is zero', function (): void {
    Voucher::query()->create([
        'code' => 'FREESHIP-CHECKOUT',
        'name' => 'Free Shipping Checkout',
        'type' => VoucherType::FreeShipping,
        'value' => 0,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    $session = new CheckoutSession;
    $session->id = 'session-free-shipping';
    $session->subtotal = 10000;
    $session->currency = 'USD';

    $result = (new VouchersAdapter)->applyVouchers($session, ['FREESHIP-CHECKOUT'], reserve: false);

    expect($result['discount'])->toBe(0)
        ->and($result['applied'])->toHaveCount(1)
        ->and($result['applied'][0]['free_shipping'])->toBeTrue();
});

it('stacks vouchers against the remaining subtotal instead of the original subtotal', function (): void {
    Cart::clear();
    Cart::clearConditions();
    Cart::clearMetadata();
    Cart::clearVouchers();

    Cart::add('stack-item', 'Stack Item', 10000, 1);

    config()->set('checkout.integrations.vouchers.allow_multiple', true);
    config()->set('vouchers.stacking.rules', [
        ['type' => 'max_vouchers', 'value' => 2],
    ]);

    Voucher::query()->create([
        'code' => 'STACK60A',
        'name' => 'Stack 60 A',
        'type' => VoucherType::Percentage,
        'value' => 6000,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    Voucher::query()->create([
        'code' => 'STACK60B',
        'name' => 'Stack 60 B',
        'type' => VoucherType::Percentage,
        'value' => 6000,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    $session = new CheckoutSession;
    $session->id = 'session-stacked-vouchers';
    $session->cart_id = (string) Cart::getId();
    $session->subtotal = 10000;
    $session->currency = 'USD';

    $result = (new VouchersAdapter)->applyVouchers($session, ['STACK60A', 'STACK60B'], reserve: false);

    expect($result['discount'])->toBe(8400)
        ->and($result['applied'])->toHaveCount(2)
        ->and(array_column($result['applied'], 'discount'))->toBe([6000, 2400]);
});

it('reuses the resolved unified voucher snapshot instead of validating it twice', function (): void {
    $voucherData = VoucherData::fromArray([
        'id' => 'reused-voucher',
        'code' => 'REUSE10',
        'name' => 'Reused Voucher',
        'type' => 'percentage',
        'value' => 1000,
        'currency' => 'USD',
        'status' => 'active',
    ]);

    $service = mock(VoucherServiceInterface::class);
    $service->shouldReceive('validate')
        ->once()
        ->andReturn(VoucherValidationResult::valid(['voucher' => $voucherData->toArray()]));

    app()->instance(VoucherServiceInterface::class, $service);

    $session = new CheckoutSession;
    $session->id = 'session-reused-voucher';
    $session->subtotal = 10000;
    $session->currency = 'USD';
    $session->billing_data = ['metadata' => ['promo_code' => 'REUSE10']];
    $session->cart_snapshot = ['metadata' => []];

    $result = (new VouchersAdapter)->applyVouchers($session, [], reserve: false);

    expect($result['discount'])->toBe(1000)
        ->and($result['applied'])->toHaveCount(1);
});

it('rejects a checkout voucher commitment without an exact identity', function (): void {
    $session = new CheckoutSession;
    $session->id = 'missing-voucher-id';

    expect(fn () => (new VouchersAdapter)->commit($session, [
        new DiscountProposal('vouchers', 'voucher:CODE', 100, code: 'CODE'),
    ]))->toThrow(InvalidArgumentException::class);
});

it('evaluates fixed discounts at the shipping target base in live and frozen checkout', function (): void {
    Cart::clear();
    Cart::clearConditions();
    Cart::clearMetadata();
    Cart::clearVouchers();

    Cart::add('target-base-item', 'Target Base Item', 10000, 1);
    Cart::addShipping('Standard Shipping', 2000, null, 'standard');

    Voucher::query()->create([
        'code' => 'SHIPPING-FIXED',
        'name' => 'Shipping Fixed',
        'type' => VoucherType::Fixed,
        'value' => 5000,
        'currency' => 'USD',
        'status' => 'active',
        'target_definition' => [
            'scope' => 'cart',
            'phase' => 'shipping',
            'application' => 'aggregate',
        ],
    ]);

    $liveSession = new CheckoutSession;
    $liveSession->id = 'target-base-live';
    $liveSession->cart_id = (string) Cart::getId();
    $liveSession->subtotal = 10000;
    $liveSession->shipping_total = 2000;
    $liveSession->currency = 'USD';

    $frozenSession = new CheckoutSession;
    $frozenSession->id = 'target-base-frozen';
    $frozenSession->subtotal = 10000;
    $frozenSession->shipping_total = 2000;
    $frozenSession->currency = 'USD';

    $live = (new VouchersAdapter)->applyVouchers($liveSession, ['SHIPPING-FIXED'], reserve: false);
    $frozen = (new VouchersAdapter)->applyVouchers($frozenSession, ['SHIPPING-FIXED'], reserve: false);

    expect($live['discount'])->toBe(2000)
        ->and($frozen['discount'])->toBe(2000);
});

it('applies percentage limits at the grand total base with snapshot parity', function (): void {
    Cart::clear();
    Cart::clearConditions();
    Cart::clearMetadata();
    Cart::clearVouchers();

    Cart::add('grand-base-item', 'Grand Base Item', 10000, 1);
    Cart::addShipping('Standard Shipping', 2000, null, 'standard');

    Voucher::query()->create([
        'code' => 'GRAND-CAP',
        'name' => 'Grand Cap',
        'type' => VoucherType::Percentage,
        'value' => 5000,
        'max_discount' => 5500,
        'currency' => 'USD',
        'status' => 'active',
        'target_definition' => [
            'scope' => 'cart',
            'phase' => 'grand_total',
            'application' => 'aggregate',
        ],
    ]);

    $liveSession = new CheckoutSession;
    $liveSession->id = 'grand-cap-live';
    $liveSession->cart_id = (string) Cart::getId();
    $liveSession->subtotal = 10000;
    $liveSession->shipping_total = 2000;
    $liveSession->currency = 'USD';

    $frozenSession = new CheckoutSession;
    $frozenSession->id = 'grand-cap-frozen';
    $frozenSession->subtotal = 10000;
    $frozenSession->shipping_total = 2000;
    $frozenSession->currency = 'USD';

    $live = (new VouchersAdapter)->applyVouchers($liveSession, ['GRAND-CAP'], reserve: false);
    $frozen = (new VouchersAdapter)->applyVouchers($frozenSession, ['GRAND-CAP'], reserve: false);

    expect($live['discount'])->toBe(5500)
        ->and($frozen['discount'])->toBe(5500);
});

it('does not resolve the voucher service when checkout has no voucher commitments', function (): void {
    app()->bind(VoucherServiceInterface::class, static function (): never {
        throw new RuntimeException('Voucher service must not be resolved');
    });

    $session = new CheckoutSession;
    $session->id = 'promotion-only-session';
    $session->discount_data = [];

    $listener = app(RedeemVouchersOnCheckoutCompleted::class);
    $listener->handle(new CheckoutCompleted($session));

    $session->discount_data = [
        'commitments' => [
            (new DiscountCommitment('promotions', 'promotion:ONLY', 100, 'reservation'))->toArray(),
        ],
    ];

    $listener->handle(new CheckoutCompleted($session));

    expect($session->discount_data['commitments'])->toHaveCount(1);
});

it('does not redeem a voucher for an incomplete checkout even when an order exists', function (): void {
    config()->set('checkout.owner.enabled', false);

    $order = Order::factory()->create(['currency' => 'MYR']);
    $session = CheckoutSession::forceCreate([
        'cart_id' => 'incomplete-voucher-checkout',
        'order_id' => $order->getKey(),
        'currency' => 'MYR',
        'discount_data' => [
            'commitments' => [
                (new DiscountCommitment(
                    'vouchers',
                    'voucher:INCOMPLETE',
                    100,
                    'INCOMPLETE',
                    ['voucher_id' => 'incomplete-voucher'],
                ))->toArray(),
            ],
        ],
    ]);

    $service = mock(VoucherServiceInterface::class);
    $service->shouldNotReceive('redeem');
    $service->shouldNotReceive('release');
    app()->instance(VoucherServiceInterface::class, $service);

    (new RedeemCheckoutVouchersJob(sessionId: $session->id, ownerIsGlobal: true))->handle();

    expect($session->fresh()->discount_data['commitments'])->toHaveCount(1);
});
