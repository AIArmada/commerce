<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\FilamentShipping\Pages\FulfillmentQueue;
use AIArmada\Orders\Contracts\FulfillmentHandler;
use AIArmada\Orders\Models\Order;
use AIArmada\Shipping\Contracts\ShippingDriverInterface;
use AIArmada\Shipping\Data\AddressData;
use AIArmada\Shipping\Data\RateQuoteData;
use AIArmada\Shipping\Features\Shipments\Actions\OrderFulfillmentHandler;
use AIArmada\Shipping\Features\Shipments\Actions\ShipmentService;
use AIArmada\Shipping\Features\Shipments\Models\Shipment;
use AIArmada\Shipping\ShippingManager;

it('exposes the carrier discovery seam on the fulfillment contract', function (): void {
    $shippingManager = Mockery::mock(ShippingManager::class);
    $shipmentService = new ShipmentService($shippingManager);
    $manualDriver = Mockery::mock(ShippingDriverInterface::class);

    $manualDriver->shouldReceive('getCarrierCode')->once()->andReturn('manual');
    $manualDriver->shouldReceive('getCarrierName')->once()->andReturn('Manual Carrier');
    $shippingManager->shouldReceive('getAvailableDrivers')->once()->andReturn(['manual', 'broken']);
    $shippingManager->shouldReceive('driver')->with('manual')->once()->andReturn($manualDriver);
    $shippingManager->shouldReceive('driver')->with('broken')->once()->andThrow(new RuntimeException('driver unavailable'));

    $handler = new OrderFulfillmentHandler($shippingManager, $shipmentService);

    expect((new ReflectionClass(FulfillmentHandler::class))->hasMethod('availableCarriers'))->toBeTrue()
        ->and($handler->availableCarriers())->toBe(['manual' => 'Manual Carrier']);
});

it('keeps the fulfillment queue fallback when a handler has no carrier method', function (): void {
    app()->instance(FulfillmentHandler::class, new class {});

    $method = new ReflectionMethod(FulfillmentQueue::class, 'getCarrierOptions');
    $method->setAccessible(true);

    expect($method->invoke(new FulfillmentQueue))->toBe([]);
});

it('maps the canonical shipping attachment into shipment data', function (): void {
    $shippingManager = app(ShippingManager::class);
    $shipmentService = new ShipmentService($shippingManager);

    $order = Order::factory()->create(['grand_total' => 5000]);
    $address = Address::create([
        'line1' => '456 Shipping Road',
        'city' => 'Johor Bahru',
        'state' => 'Johor',
        'postcode' => '80000',
        'country_code' => 'MY',
        'metadata' => [
            Order::ADDRESS_CONTACT_METADATA_KEY => [
                'first_name' => 'Shipping',
                'last_name' => 'Customer',
                'company' => 'ACME Corp',
                'phone' => '0123456789',
                'email' => 'shipping@example.com',
            ],
        ],
    ]);
    $order->attachAddress($address, type: 'shipping', isPrimary: true);

    $handler = new OrderFulfillmentHandler($shippingManager, $shipmentService);
    $result = $handler->createShipment((string) $order->getKey(), ['carrier' => 'manual', 'service' => 'standard']);

    expect($result['success'])->toBeTrue()
        ->and($result['error'])->toBeNull()
        ->and($result['tracking_number'])->toStartWith('MAN-');

    $shipment = Shipment::query()->findOrFail($result['shipment_id']);

    expect($shipment->destination_address)->toMatchArray([
        'name' => 'Shipping Customer',
        'company' => 'ACME Corp',
        'line1' => '456 Shipping Road',
        'city' => 'Johor Bahru',
        'postcode' => '80000',
        'phone' => '0123456789',
        'email' => 'shipping@example.com',
    ])->and($shipment->owner_id)->toBe($order->owner_id)
        ->and($shipment->owner_type)->toBe($order->owner_type)
        ->and($shipment->tracking_number)->toBe($result['tracking_number'])
        ->and($shipment->shipped_at)->not->toBeNull();
});

it('maps the canonical shipping attachment into carrier rate requests', function (): void {
    $shippingManager = Mockery::mock(ShippingManager::class);
    $shipmentService = new ShipmentService($shippingManager);
    $driver = Mockery::mock(ShippingDriverInterface::class);

    $driver->shouldReceive('servicesDestination')
        ->once()
        ->withArgs(function (AddressData $destination): bool {
            return $destination->name === 'Shipping Customer'
                && $destination->line1 === '789 Shipping Avenue'
                && $destination->city === 'Kuala Lumpur'
                && $destination->postcode === '50000'
                && $destination->phone === '0123456789';
        })
        ->andReturnTrue();
    $driver->shouldReceive('getRates')
        ->once()
        ->andReturn([
            new RateQuoteData(
                carrier: 'manual',
                service: 'standard',
                rate: 800,
                currency: 'MYR',
                estimatedDays: 3,
            ),
        ]);
    $shippingManager->shouldReceive('getAvailableDrivers')->once()->andReturn(['manual']);
    $shippingManager->shouldReceive('driver')->with('manual')->once()->andReturn($driver);

    $order = Order::factory()->create(['grand_total' => 5000]);
    $address = Address::create([
        'line1' => '789 Shipping Avenue',
        'city' => 'Kuala Lumpur',
        'postcode' => '50000',
        'country_code' => 'MY',
        'metadata' => [
            Order::ADDRESS_CONTACT_METADATA_KEY => [
                'first_name' => 'Shipping',
                'last_name' => 'Customer',
                'phone' => '0123456789',
            ],
        ],
    ]);
    $order->attachAddress($address, type: 'shipping', isPrimary: true);

    $handler = new OrderFulfillmentHandler($shippingManager, $shipmentService);
    $rates = $handler->getRates((string) $order->getKey());

    expect($rates)->toBe([[
        'carrier' => 'manual',
        'service' => 'standard',
        'rate' => 800,
        'currency' => 'MYR',
    ]]);
});

it('refuses shipments to destinations that fail address validation', function (): void {
    $shippingManager = Mockery::mock(ShippingManager::class);
    $shipmentService = new ShipmentService($shippingManager);

    $order = Order::factory()->create(['grand_total' => 5000]);
    $address = Address::create([
        'line1' => '456 Shipping Road',
        'city' => 'Johor Bahru',
        'state' => 'Johor',
        'postcode' => 'NOT-A-POSTCODE',
        'country_code' => 'MY',
        'metadata' => [
            Order::ADDRESS_CONTACT_METADATA_KEY => [
                'first_name' => 'Shipping',
                'last_name' => 'Customer',
            ],
        ],
    ]);
    $order->attachAddress($address, type: 'shipping', isPrimary: true);

    $handler = new OrderFulfillmentHandler($shippingManager, $shipmentService);
    $result = $handler->createShipment((string) $order->getKey(), ['carrier' => 'manual', 'service' => 'standard']);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain('not shippable')
        ->and(Shipment::query()->where('shippable_id', $order->getKey())->exists())->toBeFalse();
});

it('keeps fulfillment addressless when no canonical shipping attachment exists', function (): void {
    $shippingManager = Mockery::mock(ShippingManager::class);
    $shipmentService = new ShipmentService($shippingManager);
    $order = Order::factory()->create();
    $handler = new OrderFulfillmentHandler($shippingManager, $shipmentService);

    expect($handler->getRates((string) $order->getKey()))->toBeEmpty()
        ->and($handler->createShipment((string) $order->getKey(), []))->toMatchArray([
            'success' => false,
            'shipment_id' => null,
            'tracking_number' => null,
            'error' => 'Order has no shipping address',
        ]);
});
