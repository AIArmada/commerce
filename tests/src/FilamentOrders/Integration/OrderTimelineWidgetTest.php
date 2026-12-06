<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentOrders\Fixtures\TestOwner;
use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentOrders\Widgets\OrderTimelineWidget;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Created;
use Illuminate\Support\Carbon;

uses(FilamentTestCase::class);

beforeEach(function (): void {
    $this->resetUuidTestOwners();

    config()->set('orders.owner.enabled', true);
    config()->set('orders.owner.include_global', true);
    config()->set('orders.owner.auto_assign_on_create', false);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));
});

it('builds a timeline from payments, notes and shipment state', function (): void {
    Carbon::setTestNow(Carbon::parse('2025-01-10 10:00:00'));

    $ownerA = TestOwner::query()->create(['name' => 'Owner A']);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $order = Order::query()->make([
        'status' => Created::class,
        'currency' => 'MYR',
        'subtotal' => 10000,
        'grand_total' => 10000,
        'shipped_at' => now()->subHour(),
    ]);
    $order->assignOwner($ownerA);
    $order->save();

    $order->forceFill(['created_at' => now()->subHours(6), 'updated_at' => now()->subHours(6)])->save();

    $payment = $order->payments()->create([
        'gateway' => 'manual',
        'transaction_id' => 'txn_123',
        'amount' => 10000,
        'currency' => 'MYR',
        'status' => 'completed',
        'paid_at' => now()->subHours(3),
    ]);

    $payment->forceFill(['created_at' => now()->subHours(3), 'updated_at' => now()->subHours(3)])->save();

    $note = $order->orderNotes()->create([
        'user_id' => null,
        'content' => 'Packed and ready.',
        'visibility' => 'internal',
    ]);

    $note->forceFill(['created_at' => now()->subMinutes(30), 'updated_at' => now()->subMinutes(30)])->save();

    $widget = app(OrderTimelineWidget::class);
    $widget->mount($order);

    $events = $widget->getTimelineEvents();

    expect($events)->not->toBeEmpty();
    expect($events->pluck('type')->all())
        ->toContain('created', 'payment', 'shipped', 'note');
});
