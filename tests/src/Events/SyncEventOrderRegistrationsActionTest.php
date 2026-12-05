<?php

declare(strict_types=1);

use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Commerce\Actions\SyncEventOrderRegistrationsAction;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;

it('handles repeated order lifecycle events idempotently', function (): void {
    $event = Event::factory()->create();
    $paid = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'status' => 'pending',
        'external_order_id' => 'order-paid',
        'external_order_type' => 'order',
    ]);
    $cancelled = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'status' => 'pending',
        'external_order_id' => 'order-cancelled',
        'external_order_type' => 'order',
    ]);
    $refunded = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'status' => 'confirmed',
        'external_order_id' => '01920000-0000-7000-8000-000000000810',
        'external_order_type' => 'order',
    ]);

    $action = app(SyncEventOrderRegistrationsAction::class);

    expect($action->handle('order-paid', 'order', 'paid'))->toBe(1)
        ->and($action->handle('order-paid', 'order', 'paid'))->toBe(1)
        ->and($action->handle('order-cancelled', 'order', 'cancelled'))->toBe(1)
        ->and($action->handle('order-cancelled', 'order', 'cancelled'))->toBe(1)
        ->and($action->handle('01920000-0000-7000-8000-000000000810', 'order', 'refunded'))->toBe(1)
        ->and($action->handle('01920000-0000-7000-8000-000000000810', 'order', 'refunded'))->toBe(1);

    $refunded->refresh();

    expect($paid->fresh()->status->getValue())->toBe('confirmed')
        ->and($cancelled->fresh()->status->getValue())->toBe('cancelled')
        ->and($refunded->status->getValue())->toBe('refunded')
        ->and($refunded->refunded_at)->not->toBeNull();
});

it('keeps free registrations free on fulfillment sync', function (): void {
    $event = Event::factory()->create();
    $free = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'status' => 'pending',
        'payment_status' => 'free',
        'external_order_id' => 'order-free',
        'external_order_type' => 'order',
    ]);

    $action = app(SyncEventOrderRegistrationsAction::class);

    expect($action->handle('order-free', 'order', 'free'))->toBe(1)
        ->and($action->handle('order-free', 'order', 'free'))->toBe(1);

    $free->refresh();

    expect($free->status->getValue())->toBe('confirmed')
        ->and($free->payment_status)->toBe('free');
});

it('rejects unsupported order event types', function (): void {
    expect(fn () => app(SyncEventOrderRegistrationsAction::class)->handle('order', 'order', 'unknown'))
        ->toThrow(InvalidArgumentException::class);
});

it('keeps cancellation and refund transitions and payment state in one terminal update', function (): void {
    $event = Event::factory()->create();
    $cancelled = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'status' => 'confirmed',
        'external_order_id' => 'order-cancel-terminal',
        'external_order_type' => 'order',
        'payment_status' => 'paid',
    ]);
    $refunded = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'status' => 'refund_pending',
        'external_order_id' => '01920000-0000-7000-8000-000000000811',
        'external_order_type' => 'order',
        'payment_status' => 'paid',
        'metadata' => ['refund' => ['original_status' => 'confirmed']],
    ]);

    $action = app(SyncEventOrderRegistrationsAction::class);

    $action->handle('order-cancel-terminal', 'order', 'cancelled');
    $action->handle('order-cancel-terminal', 'order', 'cancelled');
    $action->handle('01920000-0000-7000-8000-000000000811', 'order', 'refunded');
    $action->handle('01920000-0000-7000-8000-000000000811', 'order', 'refunded');

    $cancelled->refresh();
    $refunded->refresh();

    expect($cancelled->status->getValue())->toBe('cancelled')
        ->and($cancelled->cancelled_at)->not->toBeNull()
        ->and($cancelled->payment_status)->toBe('cancelled')
        ->and($refunded->status->getValue())->toBe('refunded')
        ->and($refunded->refunded_at)->not->toBeNull()
        ->and($refunded->payment_status)->toBe('refunded');
});
