<?php

declare(strict_types=1);

use AIArmada\Cart\Cart;
use AIArmada\Cart\Events\CartCleared;
use AIArmada\Cart\Events\ItemAdded;
use AIArmada\Cart\Events\ItemRemoved;
use AIArmada\Cart\Models\CartItem;
use AIArmada\Cart\Testing\InMemoryStorage;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\CommerceSignalsIntegrationRegistrar;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Events\VoucherApplied;
use AIArmada\Vouchers\Events\VoucherRemoved;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Event;

uses(SignalsTestCase::class);

beforeEach(function (): void {
    config()->set('signals.integrations.cart.enabled', true);

    Event::forget(ItemAdded::class);
    Event::forget(ItemRemoved::class);
    Event::forget(CartCleared::class);
    Event::forget(VoucherApplied::class);
    Event::forget(VoucherRemoved::class);

    app(CommerceSignalsIntegrationRegistrar::class)->boot();
});

it('records a cart item added signal for the owner-scoped property', function (): void {
    $owner = User::query()->firstOrFail();
    $otherOwner = User::query()->create([
        'name' => 'Cart Other Owner',
        'email' => 'cart-other-owner@example.com',
        'password' => 'secret',
    ]);

    $property = TrackedProperty::query()->create([
        'name' => 'Owner A Cart Property',
        'slug' => 'owner-a-cart-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    OwnerContext::withOwner($otherOwner, static function (): void {
        TrackedProperty::query()->create([
            'name' => 'Owner B Cart Property',
            'slug' => 'owner-b-cart-property',
            'type' => 'website',
            'currency' => 'MYR',
            'timezone' => 'UTC',
            'is_active' => true,
        ]);
    });

    $storage = (new InMemoryStorage)->withOwner($owner);
    $cart = new Cart($storage, 'cart-owner-a', events: null);
    $item = new CartItem('sku-1', 'Signals T-Shirt', 4900, 2);

    Event::dispatch(new ItemAdded($item, $cart));

    app(ProcessSignalInbox::class)->run();

    $event = SignalEvent::query()->withoutOwnerScope()->sole();

    expect($event->tracked_property_id)->toBe($property->id)
        ->and($event->event_name)->toBe('cart.item.added')
        ->and($event->event_category)->toBe('cart')
        ->and($event->signal_identity_id)->not->toBeNull()
        ->and($event->signal_session_id)->not->toBeNull()
        ->and($event->properties)->toMatchArray([
            'cart_identifier' => 'cart-owner-a',
            'cart_instance' => 'default',
            'item_id' => 'sku-1',
            'item_name' => 'Signals T-Shirt',
            'quantity' => 2,
            'unit_price_minor' => 4900,
            'line_total_minor' => 9800,
        ]);
});

it('records a voucher applied signal for the owner-scoped property', function (): void {
    $owner = User::query()->firstOrFail();
    $otherOwner = User::query()->create([
        'name' => 'Voucher Other Owner',
        'email' => 'voucher-other-owner@example.com',
        'password' => 'secret',
    ]);

    $property = TrackedProperty::query()->create([
        'name' => 'Owner A Voucher Property',
        'slug' => 'owner-a-voucher-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    OwnerContext::withOwner($otherOwner, static function (): void {
        TrackedProperty::query()->create([
            'name' => 'Owner B Voucher Property',
            'slug' => 'owner-b-voucher-property',
            'type' => 'website',
            'currency' => 'MYR',
            'timezone' => 'UTC',
            'is_active' => true,
        ]);
    });

    $storage = (new InMemoryStorage)->withOwner($owner);
    $cart = new Cart($storage, 'cart-owner-voucher', events: null);

    $voucher = VoucherData::fromArray([
        'id' => 'voucher-1',
        'code' => 'WELCOME10',
        'name' => 'Welcome Discount',
        'type' => VoucherType::Fixed->value,
        'value' => 1000,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    Event::dispatch(new VoucherApplied($cart, $voucher));

    app(ProcessSignalInbox::class)->run();

    $event = SignalEvent::query()->withoutOwnerScope()->sole();

    expect($event->tracked_property_id)->toBe($property->id)
        ->and($event->event_name)->toBe('voucher.applied')
        ->and($event->event_category)->toBe('promotion')
        ->and($event->signal_identity_id)->not->toBeNull()
        ->and($event->signal_session_id)->not->toBeNull()
        ->and($event->properties)->toMatchArray([
            'cart_identifier' => 'cart-owner-voucher',
            'cart_instance' => 'default',
            'voucher_id' => 'voucher-1',
            'voucher_code' => 'WELCOME10',
            'voucher_name' => 'Welcome Discount',
            'voucher_type' => VoucherType::Fixed->value,
            'voucher_value' => 1000,
        ]);
});

it('records repeated cart and voucher interactions without collapsing them', function (): void {
    $owner = User::query()->firstOrFail();

    TrackedProperty::query()->create([
        'name' => 'Cart Retry Property',
        'slug' => 'cart-retry-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    $storage = (new InMemoryStorage)->withOwner($owner);
    $cart = new Cart($storage, 'cart-retry', events: null);
    $item = new CartItem('sku-retry', 'Retry Tee', 4900, 2);

    $first = new ItemAdded($item, $cart);
    Event::dispatch($first);
    Event::dispatch($first);
    Event::dispatch(new ItemAdded($item, $cart));

    $voucher = VoucherData::fromArray([
        'id' => 'voucher-retry',
        'code' => 'RETRY10',
        'name' => 'Retry Discount',
        'type' => VoucherType::Fixed->value,
        'value' => 1000,
        'currency' => 'MYR',
        'status' => 'active',
    ]);

    $applied = new VoucherApplied($cart, $voucher);
    Event::dispatch($applied);
    Event::dispatch($applied);
    Event::dispatch(new VoucherApplied($cart, $voucher));

    app(ProcessSignalInbox::class)->run();

    expect(SignalEvent::query()->withoutOwnerScope()->where('event_name', 'cart.item.added')->count())->toBe(2)
        ->and(SignalEvent::query()->withoutOwnerScope()->where('event_name', 'voucher.applied')->count())->toBe(2);

    Event::dispatch(new ItemAdded(new CartItem('sku-other', 'Other Tee', 4900, 1), $cart));

    app(ProcessSignalInbox::class)->run();

    expect(SignalEvent::query()->withoutOwnerScope()->where('event_name', 'cart.item.added')->count())->toBe(3);
});

it('records actual cart mutations under live consent and denies later observations after withdrawal', function (): void {
    app()->instance(ConsentTokenResolver::class, new RequestConsentTokenResolver);
    config()->set('cart.events', true);
    $owner = User::query()->firstOrFail();
    $property = TrackedProperty::query()->create(['name' => 'Real cart', 'slug' => 'real-cart']);
    $cart = new Cart((new InMemoryStorage)->withOwner($owner), 'real-cart', events: app(Dispatcher::class));
    $consent = app(ManageSignalConsent::class);

    $cart->add('sku-1', 'First item', 1000, 1);
    expect($cart->has('sku-1'))->toBeTrue()->and($property->events()->count())->toBe(0);

    request()->attributes->set('signals.consent_token', $consent->grant($property->id, 'cart-subject', ['analytics'], CarbonImmutable::now()->addDay()));
    $cart->add('sku-2', 'Second item', 2000, 1);
    $cart->remove('sku-2');

    app(ProcessSignalInbox::class)->run();

    expect($property->events()->where('event_name', 'cart.item.added')->count())->toBe(1)
        ->and($property->events()->where('event_name', 'cart.item.removed')->count())->toBe(1);

    foreach ($property->events()->get() as $signal) {
        expect($signal->source_event_id)->not->toBeNull()
            ->and($signal->idempotency_key)->toBe($signal->event_name . ':' . $signal->source_event_id)
            ->and($signal->revenue_minor)->toBe(0);
    }

    $consent->withdraw($property->id, 'cart-subject');
    $cart->add('sku-3', 'Third item', 3000, 1);
    expect($cart->has('sku-3'))->toBeTrue()->and($property->events()->count())->toBe(2);
});
