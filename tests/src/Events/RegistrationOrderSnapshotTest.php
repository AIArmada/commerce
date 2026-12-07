<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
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
        'ticket_type_id' => (string) Str::uuid(),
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

it('keeps registration order locks within the exact owner even with global reads enabled', function (): void {
    config()->set('events.owner.enabled', true);
    config()->set('events.owner.include_global', true);

    $owner = User::factory()->create();
    $other = User::factory()->create();
    $create = static function (): EventRegistration {
        $event = Event::factory()->create();

        return EventRegistration::factory()->create(['event_id' => $event->id]);
    };
    $owned = OwnerContext::withOwner($owner, $create);
    $foreign = OwnerContext::withOwner($other, $create);
    $global = OwnerContext::withOwner(null, $create);
    $connection = $owned->getConnection();
    $api = app(RegistrationsApi::class);

    OwnerContext::withOwner($owner, function () use ($api, $connection, $owned, $foreign, $global): void {
        $connection->transaction(function () use ($api, $connection, $owned, $foreign, $global): void {
            $snapshots = $api->lockOrderLinks([$owned->id, $foreign->id, $global->id], spl_object_id($connection));

            expect($snapshots)->toHaveCount(1)
                ->and($snapshots[0]->registration->id)->toBe($owned->id);
        });
    });
});

it('uses zero queries for no registration IDs and two for one or many matching registrations', function (): void {
    config()->set('events.owner.enabled', false);
    $event = Event::factory()->create();
    $registrations = EventRegistration::factory()->count(8)->create(['event_id' => $event->id]);
    $connection = $event->getConnection();
    $api = app(RegistrationsApi::class);
    $ids = $registrations->modelKeys();

    $connection->transaction(function () use ($api, $connection, $ids): void {
        $connection->enableQueryLog();

        try {
            foreach ([[[], 0], [[$ids[0]], 2], [$ids, 2]] as [$requested, $expected]) {
                $connection->flushQueryLog();
                $snapshots = $api->lockOrderLinks($requested, spl_object_id($connection));

                expect($snapshots)->toHaveCount(count($requested))
                    ->and($connection->getQueryLog())->toHaveCount($expected);
            }
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }
    });
});

it('locks event statuses in the exact owner partition with one bounded batch query', function (): void {
    config()->set('events.owner.enabled', true);
    config()->set('events.owner.include_global', true);

    $owner = User::factory()->create();
    $other = User::factory()->create();
    $owned = OwnerContext::withOwner($owner, fn () => Event::factory()->count(8)->create());
    $foreign = OwnerContext::withOwner($other, fn () => Event::factory()->create());
    $global = OwnerContext::withOwner(null, fn () => Event::factory()->create());
    $connection = $foreign->getConnection();
    $api = app(CatalogApi::class);
    $ids = $owned->modelKeys();

    OwnerContext::withOwner($owner, function () use ($api, $connection, $ids, $foreign, $global): void {
        $connection->transaction(function () use ($api, $connection, $ids, $foreign, $global): void {
            $connection->enableQueryLog();

            try {
                foreach ([[[], 0], [[$ids[0]], 1], [$ids, 1]] as [$requested, $expected]) {
                    $connection->flushQueryLog();
                    $statuses = $api->lockEventStatuses($requested, spl_object_id($connection));

                    expect($statuses)->toHaveCount(count($requested))
                        ->and($connection->getQueryLog())->toHaveCount($expected);
                }
            } finally {
                $connection->disableQueryLog();
                $connection->flushQueryLog();
            }

            $statuses = $api->lockEventStatuses([$ids[0], $foreign->id, $global->id], spl_object_id($connection));
            expect(array_keys($statuses))->toBe([$ids[0]])
                ->and(fn () => $api->lockEventStatuses([$ids[0]], spl_object_id($connection) + 1))->toThrow(RuntimeException::class);
        });
    });
});
