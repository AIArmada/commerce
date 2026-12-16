<?php

declare(strict_types=1);

use AIArmada\Cart\Cart;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\Checkout\Actions\CheckoutFinalizer;
use AIArmada\Checkout\Events\CheckoutCompleted;
use AIArmada\Checkout\Events\CheckoutStarted;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Services\CheckoutService;
use AIArmada\Checkout\Services\CheckoutStepRegistry;
use AIArmada\Checkout\Services\StepExecutor;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsCommerceTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Enums\PaymentStatus;
use AIArmada\Orders\Events\OrderPaid;
use AIArmada\Orders\Events\OrderPaymentRecorded;
use AIArmada\Orders\Events\OrderRefunded;
use AIArmada\Orders\Events\OrderRefundRecorded;
use AIArmada\Orders\Features\Payments\Actions\RegisterOrderPayment;
use AIArmada\Orders\Features\Payments\Actions\RegisterOrderRefund;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\PendingPayment;
use AIArmada\Orders\States\Returned;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Listeners\RecordCommerceSignal;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

uses(SignalsCommerceTestCase::class);

it('records a checkout completed signal for the matching owner property', function (): void {
    $owner = User::query()->firstOrFail();
    $otherOwner = User::query()->create([
        'name' => 'Other Owner',
        'email' => 'other-owner@example.com',
        'password' => 'secret',
    ]);

    $property = TrackedProperty::query()->create([
        'name' => 'Owner A Storefront',
        'slug' => 'owner-a-storefront',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    OwnerContext::withOwner($otherOwner, static function (): void {
        TrackedProperty::query()->create([
            'name' => 'Owner B Storefront',
            'slug' => 'owner-b-storefront',
            'type' => 'website',
            'currency' => 'MYR',
            'timezone' => 'UTC',
            'is_active' => true,
        ]);
    });

    $session = CheckoutSession::query()->create([
        'cart_id' => 'cart-123',
        'customer_id' => $owner->id,
        'selected_payment_gateway' => 'chip',
    ]);
    $session->forceFill([
        'status' => 'completed',
        'grand_total' => 15900,
        'currency' => 'MYR',
        'completed_at' => now(),
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    Event::dispatch(new CheckoutCompleted($session));

    expect(SignalInbox::query()->withoutOwnerScope()->count())->toBe(1)
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0);

    app(ProcessSignalInbox::class)->run();

    $event = SignalEvent::query()->withoutOwnerScope()->sole();

    expect($event->tracked_property_id)->toBe($property->id)
        ->and($event->event_name)->toBe('checkout.completed')
        ->and($event->event_category)->toBe('checkout')
        ->and($event->signal_session_id)->toBeNull()
        ->and($event->signal_identity_id)->not->toBeNull()
        ->and($event->revenue_minor)->toBe(0)
        ->and($event->properties)->toMatchArray([
            'checkout_session_id' => $session->id,
            'payment_gateway' => 'chip',
            'total_minor' => 15900,
        ]);
});

it('records a checkout started signal for the matching owner property', function (): void {
    $owner = User::query()->firstOrFail();
    $otherOwner = User::query()->create([
        'name' => 'Started Other Owner',
        'email' => 'started-other-owner@example.com',
        'password' => 'secret',
    ]);

    $property = TrackedProperty::query()->create([
        'name' => 'Owner A Checkout Funnel',
        'slug' => 'owner-a-checkout-funnel',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    OwnerContext::withOwner($otherOwner, static function (): void {
        TrackedProperty::query()->create([
            'name' => 'Owner B Checkout Funnel',
            'slug' => 'owner-b-checkout-funnel',
            'type' => 'website',
            'currency' => 'MYR',
            'timezone' => 'UTC',
            'is_active' => true,
        ]);
    });

    $session = CheckoutSession::query()->create([
        'cart_id' => 'cart-start-123',
        'customer_id' => $owner->id,
        'selected_shipping_method' => 'standard',
        'selected_payment_gateway' => 'chip',
    ]);
    $session->forceFill([
        'status' => 'pending',
        'grand_total' => 9900,
        'currency' => 'MYR',
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    Event::dispatch(new CheckoutStarted($session));

    expect(SignalInbox::query()->withoutOwnerScope()->count())->toBe(1)
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0);

    app(ProcessSignalInbox::class)->run();

    $event = SignalEvent::query()->withoutOwnerScope()->sole();

    expect($event->tracked_property_id)->toBe($property->id)
        ->and($event->event_name)->toBe('checkout.started')
        ->and($event->event_category)->toBe('checkout')
        ->and($event->signal_session_id)->toBeNull()
        ->and($event->signal_identity_id)->not->toBeNull()
        ->and($event->revenue_minor)->toBe(0)
        ->and($event->properties)->toMatchArray([
            'checkout_session_id' => $session->id,
            'payment_gateway' => 'chip',
            'shipping_method' => 'standard',
            'total_minor' => 9900,
        ]);
});

it('records an order paid signal as a conversion for the matching owner property', function (): void {
    $owner = User::query()->firstOrFail();
    $otherOwner = User::query()->create([
        'name' => 'Another Owner',
        'email' => 'another-owner@example.com',
        'password' => 'secret',
    ]);

    $property = TrackedProperty::query()->create([
        'name' => 'Owner A Orders',
        'slug' => 'owner-a-orders',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    OwnerContext::withOwner($otherOwner, static function (): void {
        TrackedProperty::query()->create([
            'name' => 'Owner B Orders',
            'slug' => 'owner-b-orders',
            'type' => 'website',
            'currency' => 'MYR',
            'timezone' => 'UTC',
            'is_active' => true,
        ]);
    });

    $order = Order::query()->create([
        'order_number' => 'ORD-' . Str::upper(Str::random(8)),
        'customer_id' => $owner->id,
        'customer_type' => $owner->getMorphClass(),
        'grand_total' => 24900,
        'currency' => 'MYR',
        'paid_at' => now(),
    ]);
    $order->forceFill([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    Event::dispatch(new OrderPaymentRecorded($order, 'txn_1001', 'chip', 24900, now()->toIso8601String()));

    expect(SignalInbox::query()->withoutOwnerScope()->count())->toBe(1)
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0);

    app(ProcessSignalInbox::class)->run();

    $event = SignalEvent::query()->withoutOwnerScope()->sole();

    expect($event->tracked_property_id)->toBe($property->id)
        ->and($event->event_name)->toBe('order.paid')
        ->and($event->event_category)->toBe('conversion')
        ->and($event->signal_session_id)->toBeNull()
        ->and($event->signal_identity_id)->not->toBeNull()
        ->and($event->revenue_minor)->toBe(24900)
        ->and($event->properties)->toMatchArray([
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'gateway' => 'chip',
            'transaction_id' => 'txn_1001',
            'paid_amount_minor' => 24900,
            'order_total_minor' => 24900,
        ]);
});

it('rejects payment and refund events whose order owner differs from the captured tuple', function (): void {
    $owner = User::query()->firstOrFail();
    $otherOwner = User::query()->create([
        'name' => 'Other Financial Owner',
        'email' => 'other-financial-owner@example.com',
        'password' => 'secret',
    ]);

    $order = Order::forceCreate([
        'order_number' => 'SIGNALS-OWNER-A',
        'grand_total' => 10000,
        'currency' => 'MYR',
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]);

    OwnerContext::withOwner($otherOwner, function () use ($order, $otherOwner): void {
        $property = TrackedProperty::query()->create([
            'name' => 'Other financial property',
            'slug' => 'other-financial-property',
            'currency' => 'MYR',
        ]);
        $otherOrder = Order::forceCreate([
            'order_number' => 'SIGNALS-OWNER-B',
            'grand_total' => 10000,
            'currency' => 'MYR',
            'owner_type' => $otherOwner->getMorphClass(),
            'owner_id' => $otherOwner->getKey(),
        ]);

        $listener = app(RecordCommerceSignal::class);
        $occurredAt = now()->toIso8601String();
        $paid = new OrderPaymentRecorded($order, 'forged-payment', 'manual', 1000, $occurredAt);
        $refunded = new OrderRefundRecorded($order, 500, 'Refund', 'forged-refund', $occurredAt);
        $paid->order = $otherOrder;
        $refunded->order = $otherOrder;

        $listener->handle($paid);
        $listener->handle($refunded);

        expect($property->events()->count())->toBe(0);

        $listener->handle(new OrderPaymentRecorded($otherOrder, 'valid-payment', 'manual', 1000, $occurredAt));
        $listener->handle(new OrderRefundRecorded($otherOrder, 500, 'Refund', 'valid-refund', $occurredAt));

        expect(SignalInbox::query()->withoutOwnerScope()->count())->toBe(2);

        app(ProcessSignalInbox::class)->run();

        expect($property->events()->count())->toBe(2)
            ->and((int) $property->events()->sum('revenue_minor'))->toBe(1000)
            ->and((int) $property->events()->sum('refunded_minor'))->toBe(500);
    });
});

it('observes actual checkout start and finalization in the source transaction without duplicate revenue', function (): void {
    app()->instance(ConsentTokenResolver::class, new RequestConsentTokenResolver);
    config()->set('checkout.owner.enabled', true);
    config()->set('checkout.owner.auto_assign_on_create', true);
    $owner = User::query()->firstOrFail();
    $property = TrackedProperty::query()->create(['name' => 'Checkout producer', 'slug' => 'checkout-producer']);
    $cart = new Cart((new InMemoryStorage)->withOwner($owner), 'checkout-producer', events: null);
    $cart->add('sku-checkout', 'Checkout item', 1000, 1);
    $cartId = (string) Str::uuid7();
    $manager = Mockery::mock(CartManagerInterface::class);
    $manager->shouldReceive('getById')->with($cartId)->andReturn($cart);
    app()->instance(CartManagerInterface::class, $manager);
    $dispatcher = app(Dispatcher::class);
    $registry = new CheckoutStepRegistry;
    $finalizer = new CheckoutFinalizer($dispatcher);
    $checkout = new CheckoutService($registry, $dispatcher, new StepExecutor($registry, $dispatcher), $finalizer);
    $consent = app(ManageSignalConsent::class);

    $checkout->startCheckout($cartId);
    expect($property->events()->count())->toBe(0);

    request()->attributes->set('signals.consent_token', $consent->grant($property->id, 'checkout-subject', ['analytics'], CarbonImmutable::now()->addDay()));
    expect(fn () => DB::transaction(function () use ($checkout, $cartId): void {
        $checkout->startCheckout($cartId);

        throw new RuntimeException('rollback checkout start');
    }))->toThrow(RuntimeException::class, 'rollback checkout start');
    expect($property->events()->count())->toBe(0);

    $session = $checkout->startCheckout($cartId);

    expect(SignalInbox::query()->withoutOwnerScope()->where('status', 'pending')->count())->toBe(1);

    app(ProcessSignalInbox::class)->run();

    expect($property->events()->where('event_name', 'checkout.started')->count())->toBe(1);

    expect(fn () => DB::transaction(function () use ($finalizer, $session): void {
        $finalizer->finalize($session);

        throw new RuntimeException('rollback checkout finalization');
    }))->toThrow(RuntimeException::class, 'rollback checkout finalization');
    expect($property->events()->where('event_name', 'checkout.completed')->count())->toBe(0);

    DB::transaction(fn () => $finalizer->finalize($session->refresh()));
    DB::transaction(fn () => $finalizer->finalize($session->refresh()));

    app(ProcessSignalInbox::class)->run();

    expect($property->events()->where('event_name', 'checkout.completed')->count())->toBe(1)
        ->and((int) $property->events()->sum('revenue_minor'))->toBe(0);
});

it('records actual committed payments and refunds once and excludes rolled-back and unconsented transactions', function (): void {
    app()->instance(ConsentTokenResolver::class, new RequestConsentTokenResolver);
    config()->set('orders.owner.enabled', true);
    config()->set('orders.owner.auto_assign_on_create', true);
    $owner = User::query()->firstOrFail();
    $property = TrackedProperty::query()->create(['name' => 'Order producer', 'slug' => 'order-producer', 'currency' => 'MYR']);
    $order = Order::forceCreate([
        'order_number' => 'SIGNALS-PAYMENT',
        'status' => PendingPayment::class,
        'subtotal' => 10000,
        'grand_total' => 10000,
        'currency' => 'MYR',
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]);
    $payment = new RegisterOrderPayment;
    $consent = app(ManageSignalConsent::class);
    $payment->execute($order, 'without-consent', 'manual', 1000);
    expect($order->payments()->count())->toBe(1)->and($property->events()->count())->toBe(0);

    request()->attributes->set('signals.consent_token', $consent->grant($property->id, 'order-subject', ['analytics'], CarbonImmutable::now()->addDay()));
    $paidDispatched = 0;
    $refundDispatched = 0;
    Event::listen(OrderPaid::class, function () use (&$paidDispatched): void {
        $paidDispatched++;
    });
    Event::listen(OrderRefunded::class, function () use (&$refundDispatched): void {
        $refundDispatched++;
    });
    expect(fn () => DB::transaction(function () use ($payment, $order, $property, &$paidDispatched): void {
        $payment->execute($order, 'rolled-back', 'manual', 2000);
        expect(SignalInbox::query()->withoutOwnerScope()->where('status', 'pending')->count())->toBe(1)
            ->and($property->events()->where('event_name', 'order.paid')->count())->toBe(0)
            ->and($paidDispatched)->toBe(0);

        throw new RuntimeException('rollback payment');
    }))->toThrow(RuntimeException::class, 'rollback payment');
    expect($order->payments()->count())->toBe(1)->and($property->events()->count())->toBe(0)
        ->and($paidDispatched)->toBe(0);

    $payment->execute($order->refresh(), 'committed-payment', 'manual', 3000);
    $payment->execute($order->refresh(), 'committed-payment', 'manual', 3000);

    app(ProcessSignalInbox::class)->run();

    expect($paidDispatched)->toBe(1)
        ->and($order->payments()->count())->toBe(2)
        ->and($property->events()->where('event_name', 'order.paid')->count())->toBe(1)
        ->and((int) $property->events()->sum('revenue_minor'))->toBe(3000)
        ->and($property->events()->where('event_name', 'order.paid')->sole()->occurred_at->getTimestamp())
        ->toBe($order->payments()->where('transaction_id', 'committed-payment')->sole()->paid_at?->getTimestamp());

    $returned = Order::forceCreate([
        'order_number' => 'SIGNALS-RETURNED',
        'status' => Returned::class,
        'subtotal' => 5000,
        'grand_total' => 5000,
        'currency' => 'MYR',
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]);
    $returned->payments()->create([
        'transaction_id' => 'previous-payment',
        'gateway' => 'manual',
        'amount' => 5000,
        'currency' => 'MYR',
        'status' => PaymentStatus::Completed,
        'paid_at' => CarbonImmutable::now(),
    ]);
    $returned->forceFill(['updated_at' => CarbonImmutable::now()->subDay()])->saveQuietly();
    $refund = new RegisterOrderRefund;
    expect(fn () => DB::transaction(function () use ($refund, $returned, $property, &$refundDispatched): void {
        $refund->execute($returned, 500, 'rolled-back-refund', 'Returned item');
        expect(SignalInbox::query()->withoutOwnerScope()->where('status', 'pending')->count())->toBe(1)
            ->and($property->events()->where('event_name', 'order.refunded')->count())->toBe(0)
            ->and($refundDispatched)->toBe(0);

        throw new RuntimeException('rollback refund');
    }))->toThrow(RuntimeException::class, 'rollback refund');
    expect($returned->refunds()->count())->toBe(0)
        ->and($property->events()->where('event_name', 'order.refunded')->count())->toBe(0)
        ->and($refundDispatched)->toBe(0);
    $refund->execute($returned->refresh(), 1000, 'committed-refund', 'Returned item');
    $refund->execute($returned, 1000, 'committed-refund', 'Returned item');

    app(ProcessSignalInbox::class)->run();

    expect($refundDispatched)->toBe(1)
        ->and($returned->refunds()->count())->toBe(1)
        ->and($property->events()->where('event_name', 'order.refunded')->count())->toBe(1)
        ->and((int) $property->events()->sum('refunded_minor'))->toBe(1000)
        ->and($property->events()->where('event_name', 'order.refunded')->sole()->occurred_at->getTimestamp())
        ->toBe($returned->refunds()->sole()->refunded_at?->getTimestamp());

    [$pendingRefund] = $refund->createPending($returned->refresh(), 500, 'pending-refund', 'Provider return');
    expect($pendingRefund->isPending())->toBeTrue()
        ->and($property->events()->where('event_name', 'order.refunded')->count())->toBe(1);

    expect(fn () => DB::transaction(function () use ($refund, $pendingRefund, $property, &$refundDispatched): void {
        $refund->completePending($pendingRefund);
        expect(SignalInbox::query()->withoutOwnerScope()->where('status', 'pending')->count())->toBe(1)
            ->and($property->events()->where('event_name', 'order.refunded')->count())->toBe(1)
            ->and($refundDispatched)->toBe(1);

        throw new RuntimeException('rollback provider refund');
    }))->toThrow(RuntimeException::class, 'rollback provider refund');

    expect($pendingRefund->refresh()->isPending())->toBeTrue()
        ->and($property->events()->where('event_name', 'order.refunded')->count())->toBe(1)
        ->and($refundDispatched)->toBe(1);

    $refund->completePending($pendingRefund);
    $refund->completePending($pendingRefund->refresh());

    app(ProcessSignalInbox::class)->run();

    expect($pendingRefund->refresh()->isCompleted())->toBeTrue()
        ->and($refundDispatched)->toBe(2)
        ->and($property->events()->where('event_name', 'order.refunded')->count())->toBe(2)
        ->and((int) $property->events()->sum('refunded_minor'))->toBe(1500)
        ->and($property->events()->where('source_event_id', $pendingRefund->getKey())->sole()->occurred_at->getTimestamp())
        ->toBe($pendingRefund->refunded_at?->getTimestamp());

    $consent->withdraw($property->id, 'order-subject');
    $payment->execute($order->refresh(), 'after-withdrawal', 'manual', 1000);
    expect($order->payments()->count())->toBe(3)->and($property->events()->count())->toBe(3);
});
