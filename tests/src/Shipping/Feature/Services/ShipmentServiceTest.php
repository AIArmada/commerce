<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Shipping\Contracts\ShippingDriverInterface;
use AIArmada\Shipping\Data\AddressData;
use AIArmada\Shipping\Data\CarrierOperationResult;
use AIArmada\Shipping\Data\DriverCapability;
use AIArmada\Shipping\Data\LabelData;
use AIArmada\Shipping\Data\ShipmentData;
use AIArmada\Shipping\Data\ShipmentItemData;
use AIArmada\Shipping\Exceptions\ShipmentAlreadyShippedException;
use AIArmada\Shipping\Exceptions\ShipmentNotCancellableException;
use AIArmada\Shipping\Features\Shipments\Actions\ShipmentService;
use AIArmada\Shipping\Features\Shipments\Exceptions\InvalidStatusTransitionException;
use AIArmada\Shipping\Features\Shipments\Models\Shipment;
use AIArmada\Shipping\Features\Shipments\States\Cancelled;
use AIArmada\Shipping\Features\Shipments\States\Delivered;
use AIArmada\Shipping\Features\Shipments\States\Draft;
use AIArmada\Shipping\Features\Shipments\States\InTransit;
use AIArmada\Shipping\Features\Shipments\States\Pending;
use AIArmada\Shipping\Features\Shipments\States\Shipped;
use AIArmada\Shipping\ShippingManager;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

describe('ShipmentService', function (): void {
    beforeEach(function (): void {
        $this->service = app(ShipmentService::class);
        $this->manager = app(ShippingManager::class);
    });

    it('can create a shipment', function (): void {
        $origin = new AddressData(
            name: 'Test Origin',
            phone: '123-456-7890',
            line1: '123 Origin St',
            postcode: '12345',
            country: 'US',
            city: 'Origin City',
            state: 'OS'
        );

        $destination = new AddressData(
            name: 'Test Destination',
            phone: '987-654-3210',
            line1: '456 Dest St',
            postcode: '67890',
            country: 'US',
            city: 'Dest City',
            state: 'DS'
        );

        $items = [
            new ShipmentItemData(
                name: 'Test Item',
                quantity: 2,
                weight: 500,
                declaredValue: 1000
            ),
        ];

        $data = new ShipmentData(
            reference: 'TEST-SHIP-001',
            carrierCode: 'null',
            serviceCode: 'standard',
            origin: $origin,
            destination: $destination,
            items: $items
        );

        $shipment = $this->service->create($data, '01920000-0000-7000-8000-000000000301', 'TestOwner');

        expect($shipment)->toBeInstanceOf(Shipment::class);
        expect($shipment->reference)->toBe('TEST-SHIP-001');
        expect($shipment->carrier_code)->toBe('null');
        expect($shipment->status)->toBeInstanceOf(Draft::class);
        expect($shipment->owner_id)->toBe('01920000-0000-7000-8000-000000000301');
        expect($shipment->owner_type)->toBe('TestOwner');
        expect($shipment->items)->toHaveCount(1);
        expect($shipment->items->first()->name)->toBe('Test Item');
        expect($shipment->total_weight)->toBe(1000);
    });

    it('enforces owner context when owner scoping is enabled', function (): void {
        config(['shipping.owner.enabled' => true]);

        $owner = new class extends Model
        {
            public $incrementing = false;

            protected $keyType = 'string';
        };
        $owner->setAttribute('id', '01920000-0000-7000-8000-000000000301');

        OwnerContext::setForRequest($owner);

        $origin = new AddressData(
            name: 'Test Origin',
            phone: '123-456-7890',
            line1: '123 Origin St',
            postcode: '12345',
            country: 'US'
        );

        $destination = new AddressData(
            name: 'Test Destination',
            phone: '987-654-3210',
            line1: '456 Dest St',
            postcode: '67890',
            country: 'US'
        );

        $data = new ShipmentData(
            reference: 'TEST-SHIP-OWNER',
            carrierCode: 'null',
            serviceCode: 'standard',
            origin: $origin,
            destination: $destination,
            items: [new ShipmentItemData(name: 'Item', quantity: 1, weight: 100)]
        );

        expect(fn () => $this->service->create($data, 'other-owner', 'OtherOwner'))
            ->toThrow(AuthorizationException::class);

        $shipment = $this->service->create($data);

        expect($shipment->owner_id)->toBe('01920000-0000-7000-8000-000000000301');
        expect($shipment->owner_type)->toBe(Model::class . '@anonymous');

        config(['shipping.owner.enabled' => false]);
    });

    it('can mark shipment as pending', function (): void {
        $shipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '01920000-0000-7000-8000-000000000301',
            'reference' => 'TEST-PENDING',
            'carrier_code' => 'null',
            'origin_address' => ['name' => 'Origin'],
            'destination_address' => ['name' => 'Dest'],
        ]);

        $updated = $this->service->markPending($shipment);

        expect($updated->status)->toBeInstanceOf(Pending::class);
        expect($updated->events)->toHaveCount(1);
        expect($updated->events->first()->description)->toBe('Shipment marked as pending');
    });

    it('cannot mark non-draft shipment as pending', function (): void {
        $shipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '01920000-0000-7000-8000-000000000301',
            'reference' => 'TEST-PENDING-FAIL',
            'carrier_code' => 'null',
            'status' => Pending::class,
            'origin_address' => ['name' => 'Origin'],
            'destination_address' => ['name' => 'Dest'],
        ]);

        expect(fn () => $this->service->markPending($shipment))
            ->toThrow(InvalidStatusTransitionException::class);
    });

    it('can update shipment status', function (): void {
        $shipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '01920000-0000-7000-8000-000000000301',
            'reference' => 'TEST-STATUS',
            'carrier_code' => 'null',
            'origin_address' => ['name' => 'Origin'],
            'destination_address' => ['name' => 'Dest'],
        ]);

        $updated = $this->service->updateStatus($shipment, Pending::class, 'Test status update');

        expect($updated->status)->toBeInstanceOf(Pending::class);
        expect($updated->events)->toHaveCount(1);
        expect($updated->events->first()->description)->toBe('Test status update');
    });

    it('cannot update to invalid status', function (): void {
        $shipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '01920000-0000-7000-8000-000000000301',
            'reference' => 'TEST-INVALID-STATUS',
            'carrier_code' => 'null',
            'origin_address' => ['name' => 'Origin'],
            'destination_address' => ['name' => 'Dest'],
        ]);

        expect(fn () => $this->service->updateStatus($shipment, Delivered::class))
            ->toThrow(InvalidStatusTransitionException::class);
    });

    it('can cancel a cancellable shipment', function (): void {
        $shipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '01920000-0000-7000-8000-000000000301',
            'reference' => 'TEST-CANCEL',
            'carrier_code' => 'null',
            'origin_address' => ['name' => 'Origin'],
            'destination_address' => ['name' => 'Dest'],
        ]);

        $cancelled = $this->service->cancel($shipment, 'Test cancellation');

        expect($cancelled->status)->toBeInstanceOf(Cancelled::class);
        expect($cancelled->events)->toHaveCount(1);
        expect($cancelled->events->first()->description)->toBe('Test cancellation');
    });

    it('cannot cancel non-cancellable shipment', function (): void {
        $shipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '01920000-0000-7000-8000-000000000301',
            'reference' => 'TEST-CANCEL-FAIL',
            'carrier_code' => 'null',
            'status' => Shipped::class,
            'origin_address' => ['name' => 'Origin'],
            'destination_address' => ['name' => 'Dest'],
        ]);

        expect(fn () => $this->service->cancel($shipment))
            ->toThrow(ShipmentNotCancellableException::class);
    });

    it('can recalculate shipment weight', function (): void {
        $shipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '01920000-0000-7000-8000-000000000301',
            'reference' => 'TEST-WEIGHT',
            'carrier_code' => 'null',
            'origin_address' => ['name' => 'Origin'],
            'destination_address' => ['name' => 'Dest'],
        ]);

        $shipment->items()->create([
            'name' => 'Heavy Item',
            'quantity' => 3,
            'weight' => 200,
            'declared_value' => 500,
        ]);

        $shipment->items()->create([
            'name' => 'Light Item',
            'quantity' => 1,
            'weight' => 100,
            'declared_value' => 200,
        ]);

        $updated = $this->service->recalculateWeight($shipment);

        expect($updated->total_weight)->toBe(700);
    });

    it('sets delivered_at when status changes to delivered', function (): void {
        $shipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '01920000-0000-7000-8000-000000000301',
            'reference' => 'TEST-DELIVERED',
            'carrier_code' => 'null',
            'status' => InTransit::class,
            'origin_address' => ['name' => 'Origin'],
            'destination_address' => ['name' => 'Dest'],
        ]);

        $updated = $this->service->updateStatus($shipment, Delivered::class);

        expect($updated->status)->toBeInstanceOf(Delivered::class);
        expect($updated->delivered_at)->not->toBeNull();
    });

    it('can ship a pending shipment', function (): void {
        $shipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '01920000-0000-7000-8000-000000000301',
            'reference' => 'TEST-SHIP',
            'carrier_code' => 'null',
            'status' => Pending::class,
            'origin_address' => [
                'name' => 'Test Origin',
                'phone' => '123-456-7890',
                'line1' => '123 Origin St',
                'postcode' => '12345',
                'country' => 'US',
                'city' => 'Origin City',
                'state' => 'OS',
            ],
            'destination_address' => [
                'name' => 'Test Destination',
                'phone' => '987-654-3210',
                'line1' => '456 Dest St',
                'postcode' => '67890',
                'country' => 'US',
                'city' => 'Dest City',
                'state' => 'DS',
            ],
        ]);

        $mockResult = CarrierOperationResult::succeeded(
            trackingNumber: 'TRACK123',
            carrierReference: 'CARRIER123',
        );

        $mockDriver = Mockery::mock(ShippingDriverInterface::class);
        $mockDriver->shouldReceive('createShipment')->andReturn($mockResult);
        $mockDriver->shouldReceive('supports')->with(DriverCapability::LabelGeneration)->andReturn(false);

        $this->manager = Mockery::mock(ShippingManager::class);
        $this->manager->shouldReceive('driver')->with('null')->andReturn($mockDriver);

        app()->instance(ShippingManager::class, $this->manager);

        $service = new ShipmentService($this->manager);

        $shipped = $service->ship($shipment);

        expect($shipped->status)->toBeInstanceOf(Shipped::class);
        expect($shipped->tracking_number)->toBe('TRACK123');
        expect($shipped->carrier_reference)->toBe('CARRIER123');
        expect($shipped->shipped_at)->not->toBeNull();
        expect($shipped->events)->toHaveCount(1);
        expect($shipped->events->first()->description)->toBe('Shipment created with carrier');
    });

    it('cannot ship non-pending shipment', function (): void {
        $shipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '01920000-0000-7000-8000-000000000301',
            'reference' => 'TEST-SHIP',
            'carrier_code' => 'null',
            'status' => Shipped::class,
            'origin_address' => [
                'name' => 'Test Origin',
                'phone' => '123-456-7890',
                'line1' => '123 Origin St',
                'postcode' => '12345',
                'country' => 'US',
                'city' => 'Origin City',
                'state' => 'OS',
            ],
            'destination_address' => [
                'name' => 'Test Destination',
                'phone' => '987-654-3210',
                'line1' => '456 Dest St',
                'postcode' => '67890',
                'country' => 'US',
                'city' => 'Dest City',
                'state' => 'DS',
            ],
        ]);

        expect(fn () => $this->service->ship($shipment))
            ->toThrow(ShipmentAlreadyShippedException::class);
    });

    it('can generate shipping label', function (): void {
        $shipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '01920000-0000-7000-8000-000000000301',
            'reference' => 'TEST-LABEL',
            'carrier_code' => 'null',
            'status' => Shipped::class,
            'tracking_number' => 'TRACK123',
            'origin_address' => [
                'name' => 'Test Origin',
                'phone' => '123-456-7890',
                'line1' => '123 Origin St',
                'postcode' => '12345',
                'country' => 'US',
                'city' => 'Origin City',
                'state' => 'OS',
            ],
            'destination_address' => [
                'name' => 'Test Destination',
                'phone' => '987-654-3210',
                'line1' => '456 Dest St',
                'postcode' => '67890',
                'country' => 'US',
                'city' => 'Dest City',
                'state' => 'DS',
            ],
        ]);

        $mockLabelData = new LabelData(
            format: 'pdf',
            url: 'https://example.com/label.pdf',
            content: base64_encode('fake pdf content'),
            size: 'a4',
            trackingNumber: 'TRACK123'
        );

        $mockDriver = Mockery::mock(ShippingDriverInterface::class);
        $mockDriver->shouldReceive('generateLabel')->with('TRACK123', [])->andReturn($mockLabelData);

        $this->manager = Mockery::mock(ShippingManager::class);
        $this->manager->shouldReceive('driver')->with('null')->andReturn($mockDriver);

        app()->instance(ShippingManager::class, $this->manager);

        $service = new ShipmentService($this->manager);

        $label = $service->generateLabel($shipment);

        expect($label->format)->toBe('pdf');
        expect($label->url)->toBe('https://example.com/label.pdf');
        expect($label->size)->toBe('a4');
        expect($shipment->fresh()->latestLabel()->url)->toBe('https://example.com/label.pdf');
        expect($shipment->fresh()->latestLabel()->format)->toBe('pdf');
    });

    it('cannot generate label without tracking number', function (): void {
        $shipment = Shipment::create([
            'owner_type' => 'TestOwner',
            'owner_id' => '01920000-0000-7000-8000-000000000301',
            'reference' => 'TEST-LABEL',
            'carrier_code' => 'null',
            'status' => Pending::class,
            'origin_address' => ['name' => 'Origin'],
            'destination_address' => ['name' => 'Dest'],
        ]);

        expect(fn () => $this->service->generateLabel($shipment))
            ->toThrow(RuntimeException::class, 'Cannot generate label for shipment without tracking number');
    });
});
