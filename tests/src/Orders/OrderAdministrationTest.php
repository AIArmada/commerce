<?php

declare(strict_types=1);

use AIArmada\Orders\Contracts\OrderAdministration;
use AIArmada\Orders\Contracts\OrderNotes;
use AIArmada\Orders\Contracts\OrderPaymentRetention;
use AIArmada\Orders\Features\Payments\Actions\RegisterOrderPayment;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Created;
use AIArmada\Orders\States\PendingPayment;
use AIArmada\Orders\States\Processing;

beforeEach(function (): void {
    config()->set('orders.owner.enabled', false);
    config()->set('orders.owner.auto_assign_on_create', false);
});

it('creates draft orders and restricts administrative edits to notes', function (): void {
    $admin = app(OrderAdministration::class);
    $id = $admin->createDraft('Customer note', 'Internal note');
    $order = Order::query()->findOrFail($id);

    expect($order->status)->toBeInstanceOf(Created::class)
        ->and($order->notes)->toBe('Customer note')
        ->and($order->internal_notes)->toBe('Internal note');

    $admin->updateNotes($id, ['notes' => 'Updated', 'grand_total' => 9999]);

    expect($order->refresh()->notes)->toBe('Updated')
        ->and($order->grand_total)->toBe(0);

    $admin->deleteDrafts([$id]);
    expect(Order::query()->find($id))->toBeNull();
});

it('protects partially paid orders from administrative deletion', function (): void {
    $order = Order::query()->create([
        'status' => PendingPayment::class,
        'currency' => 'MYR',
        'subtotal' => 10000,
        'grand_total' => 10000,
    ]);
    app(RegisterOrderPayment::class)->execute($order, 'partial-' . $order->getKey(), 'manual', 5000);

    expect(fn () => app(OrderAdministration::class)->deleteDrafts([(string) $order->getKey()]))
        ->toThrow(LogicException::class);

    expect($order->refresh()->getTotalPaid())->toBe(5000)
        ->and($order->payments()->count())->toBe(1);
});

it('rejects deletion of a free order that has entered processing', function (): void {
    $order = Order::query()->create([
        'status' => Processing::class,
        'currency' => 'MYR',
        'grand_total' => 0,
    ]);

    expect(fn () => app(OrderAdministration::class)->deleteDrafts([(string) $order->getKey()]))
        ->toThrow(LogicException::class);

    expect(Order::query()->find($order->getKey()))->not->toBeNull();
});

it('prevents model deletion from orphaning payment records', function (): void {
    $order = Order::query()->create([
        'status' => PendingPayment::class,
        'currency' => 'MYR',
        'subtotal' => 10000,
        'grand_total' => 10000,
    ]);
    app(RegisterOrderPayment::class)->execute($order, 'retention-' . $order->getKey(), 'manual', 5000);

    expect(fn (): ?bool => $order->delete())->toThrow(LogicException::class);

    expect($order->refresh()->payments()->count())->toBe(1);
});

it('removes items and notes atomically with a forced order deletion', function (): void {
    $order = Order::query()->create([
        'status' => PendingPayment::class,
        'currency' => 'MYR',
        'subtotal' => 10000,
        'grand_total' => 10000,
    ]);
    $order->items()->create([
        'name' => 'Retained item',
        'quantity' => 1,
        'unit_price' => 10000,
    ]);
    $order->orderNotes()->create([
        'content' => 'Retained note',
        'visibility' => 'internal',
    ]);
    app(RegisterOrderPayment::class)->execute($order, 'force-' . $order->getKey(), 'manual', 10000);

    expect($order->delete(force: true))->toBeTrue();

    expect(Order::query()->find($order->getKey()))->toBeNull()
        ->and($order->payments()->withoutOwnerScope()->count())->toBe(0)
        ->and($order->items()->withoutOwnerScope()->count())->toBe(0)
        ->and($order->orderNotes()->withoutOwnerScope()->count())->toBe(0);
});

it('rolls back financial record cleanup unless the parent order is deleted', function (): void {
    $order = Order::query()->create([
        'status' => PendingPayment::class,
        'currency' => 'MYR',
        'subtotal' => 10000,
        'grand_total' => 10000,
    ]);
    app(RegisterOrderPayment::class)->execute($order, 'rollback-' . $order->getKey(), 'manual', 5000);

    expect(fn () => app(OrderPaymentRetention::class)->deleteOrder((string) $order->getKey(), true, static fn (): bool => true))
        ->toThrow(LogicException::class, 'requires deletion of the parent order');

    expect($order->refresh()->payments()->count())->toBe(1)
        ->and($order->getTotalPaid())->toBe(5000);
});

it('rolls back a batch of order note deletions when any deletion is vetoed', function (): void {
    $id = app(OrderAdministration::class)->createDraft(null, null);
    $order = Order::query()->findOrFail($id);
    $notes = app(OrderNotes::class);
    $first = $notes->add($id, 'First note', 'internal');
    $second = $notes->add($id, 'Second note', 'internal');
    $model = $order->orderNotes()->getRelated();
    $model::deleting(static fn ($record): bool => $record->getKey() !== $second);

    expect(fn () => $notes->remove($id, [$first, $second]))
        ->toThrow(RuntimeException::class, 'Order note deletion was cancelled.')
        ->and($order->orderNotes()->count())->toBe(2);
});
