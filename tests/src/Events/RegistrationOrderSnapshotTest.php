<?php

declare(strict_types=1);

use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Registrations\Api\RegistrationsApi;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationItem;
use Illuminate\Support\Str;

it('locks exact order links in a batch and rejects another connection', function (): void {
    config()->set('events.owner.enabled', false);
    $event = Event::factory()->create();
    $orderId = (string) Str::uuid();
    $first = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'external_order_id' => $orderId,
        'external_order_type' => 'order',
        'status' => 'cancelled',
    ]);
    $foreign = EventRegistration::factory()->create([
        'event_id' => $event->id,
        'external_order_id' => (string) Str::uuid(),
        'external_order_type' => 'order',
    ]);
    $line = EventRegistrationItem::factory()->create([
        'event_id' => $event->id,
        'event_registration_id' => $first->id,
        'external_order_item_id' => (string) Str::uuid(),
        'external_order_item_type' => 'order-item',
    ]);
    $api = app(RegistrationsApi::class);
    $connection = $first->getConnection();

    $connection->transaction(function () use ($api, $connection, $first, $foreign, $orderId, $line): void {
        $snapshots = $api->lockOrderLinks([$first->id, $foreign->id, $first->id], spl_object_id($connection), $orderId, 'order');

        expect($snapshots)->toHaveCount(1)
            ->and($snapshots[0]->registration->id)->toBe($first->id)
            ->and($snapshots[0]->registration->status)->toBe('cancelled')
            ->and($snapshots[0]->items)->toHaveCount(1)
            ->and($snapshots[0]->items[0]->externalOrderItemId)->toBe($line->external_order_item_id)
            ->and(fn () => $api->lockOrderLinks([$first->id], spl_object_id($connection) + 1))->toThrow(RuntimeException::class);
    });
});
