<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\CanonicalJson;
use AIArmada\Shipping\Data\TrackingStatus;
use AIArmada\Shipping\Features\Shipments\Actions\UpdateShipmentStatus;
use AIArmada\Shipping\Features\Shipments\Exceptions\InvalidStatusTransitionException;
use AIArmada\Shipping\Features\Shipments\Models\Shipment;
use AIArmada\Shipping\Features\Shipments\Models\ShipmentEvent;
use AIArmada\Shipping\Features\Shipments\States\Delivered;
use AIArmada\Shipping\Features\Shipments\States\Draft;
use AIArmada\Shipping\Features\Shipments\States\InTransit;
use AIArmada\Shipping\Features\Shipments\States\Pending;
use AIArmada\Shipping\Features\Shipments\States\Shipped;

describe('UpdateShipmentStatus', function (): void {
    it('can update shipment status to shipped', function (): void {
        $shipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => 'test-owner-123',
            'reference' => 'TEST-001',
            'carrier_code' => 'test-carrier',
            'status' => Pending::class,
            'origin_address' => [
                'name' => 'Test Origin',
                'line1' => '123 Origin St',
                'city' => 'Origin City',
                'state' => 'OS',
                'postcode' => '12345',
                'country' => 'US',
            ],
            'destination_address' => [
                'name' => 'Test Destination',
                'line1' => '456 Dest St',
                'city' => 'Dest City',
                'state' => 'DS',
                'postcode' => '67890',
                'country' => 'US',
            ],
        ]);

        $action = new UpdateShipmentStatus;
        $updatedShipment = $action->handle($shipment, Shipped::class, 'Package shipped', 'Warehouse A');

        expect($updatedShipment->status)->toBeInstanceOf(Shipped::class);
        expect($updatedShipment->shipped_at)->not->toBeNull();
        expect($updatedShipment->delivered_at)->toBeNull();

        $event = ShipmentEvent::where('shipment_id', $shipment->id)->first();
        expect($event)->not->toBeNull();
        expect($event->normalized_status)->toBe(TrackingStatus::PickedUp);
        expect($event->description)->toBe('Package shipped');
        expect($event->location)->toBe('Warehouse A');
    });

    it('can update shipment status to delivered', function (): void {
        $shipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => 'test-owner-123',
            'reference' => 'TEST-002',
            'carrier_code' => 'test-carrier',
            'status' => InTransit::class,
            'shipped_at' => now()->subDay(),
            'origin_address' => [
                'name' => 'Test Origin',
                'line1' => '123 Origin St',
                'city' => 'Origin City',
                'state' => 'OS',
                'postcode' => '12345',
                'country' => 'US',
            ],
            'destination_address' => [
                'name' => 'Test Destination',
                'line1' => '456 Dest St',
                'city' => 'Dest City',
                'state' => 'DS',
                'postcode' => '67890',
                'country' => 'US',
            ],
        ]);

        $action = new UpdateShipmentStatus;
        $updatedShipment = $action->handle($shipment, Delivered::class, 'Package delivered', 'Customer doorstep');

        expect($updatedShipment->status)->toBeInstanceOf(Delivered::class);
        expect($updatedShipment->delivered_at)->not->toBeNull();

        $event = ShipmentEvent::where('shipment_id', $shipment->id)->latest()->first();
        expect($event)->not->toBeNull();
        expect($event->normalized_status)->toBe(TrackingStatus::Delivered);
        expect($event->description)->toBe('Package delivered');
        expect($event->location)->toBe('Customer doorstep');
    });

    it('can update shipment status with metadata', function (): void {
        $shipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => 'test-owner-123',
            'reference' => 'TEST-003',
            'carrier_code' => 'test-carrier',
            'status' => Shipped::class,
            'origin_address' => [
                'name' => 'Test Origin',
                'line1' => '123 Origin St',
                'city' => 'Origin City',
                'state' => 'OS',
                'postcode' => '12345',
                'country' => 'US',
            ],
            'destination_address' => [
                'name' => 'Test Destination',
                'line1' => '456 Dest St',
                'city' => 'Dest City',
                'state' => 'DS',
                'postcode' => '67890',
                'country' => 'US',
            ],
        ]);

        $metadata = ['tracking_number' => '1Z999AA1234567890', 'carrier' => 'UPS'];

        $action = new UpdateShipmentStatus;
        $updatedShipment = $action->handle($shipment, InTransit::class, 'In transit', null, $metadata);

        expect($updatedShipment->status)->toBeInstanceOf(InTransit::class);

        $event = ShipmentEvent::where('shipment_id', $shipment->id)->first();
        expect($event)->not->toBeNull();
        expect($event->normalized_status)->toBe(TrackingStatus::InTransit);
        expect(CanonicalJson::normalize($event->raw_data))->toBe(CanonicalJson::normalize($metadata));
    });

    it('rejects invalid status transitions', function (): void {
        $shipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => 'test-owner-123',
            'reference' => 'TEST-004',
            'carrier_code' => 'test-carrier',
            'status' => Draft::class,
            'origin_address' => ['name' => 'Origin'],
            'destination_address' => ['name' => 'Dest'],
        ]);

        $action = new UpdateShipmentStatus;

        expect(fn () => $action->handle($shipment, Delivered::class))
            ->toThrow(InvalidStatusTransitionException::class);
    });
});

it('rejects a stale shipment transition after the persisted state changed', function (): void {
    $shipment = Shipment::query()->create([
        'reference' => 'STALE-STATUS',
        'carrier_code' => 'manual',
        'status' => Pending::class,
        'origin_address' => [],
        'destination_address' => [],
    ]);
    $stale = $shipment->fresh();
    $action = new UpdateShipmentStatus;
    $action->handle($shipment, Shipped::class);
    $action->handle($shipment, InTransit::class);
    $action->handle($shipment, Delivered::class);

    expect(fn () => $action->handle($stale, Shipped::class))->toThrow(InvalidStatusTransitionException::class)
        ->and($shipment->fresh()->status)->toBeInstanceOf(Delivered::class)
        ->and($shipment->events()->count())->toBe(3);
});

it('rolls back a shipment status change when its tracking event is cancelled', function (): void {
    $shipment = Shipment::query()->create([
        'reference' => 'CANCELLED-STATUS-EVENT',
        'carrier_code' => 'manual',
        'status' => Pending::class,
        'origin_address' => [],
        'destination_address' => [],
    ]);

    ShipmentEvent::creating(static fn (): bool => false);

    try {
        expect(fn () => (new UpdateShipmentStatus)->handle($shipment, Shipped::class))
            ->toThrow(RuntimeException::class, 'Shipment status event creation was cancelled.')
            ->and($shipment->fresh()->status)->toBeInstanceOf(Pending::class)
            ->and($shipment->events()->count())->toBe(0);
    } finally {
        ShipmentEvent::flushEventListeners();
        ShipmentEvent::clearBootedModels();
    }
});
