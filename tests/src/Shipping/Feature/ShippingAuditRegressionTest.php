<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Orders\Contracts\FulfillmentHandler;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Processing;
use AIArmada\Shipping\Contracts\ShippingDriverInterface;
use AIArmada\Shipping\Data\AddressData;
use AIArmada\Shipping\Data\CarrierOperationResult;
use AIArmada\Shipping\Data\DriverCapability;
use AIArmada\Shipping\Data\PackageData;
use AIArmada\Shipping\Data\RateQuoteData;
use AIArmada\Shipping\Data\ShipmentData;
use AIArmada\Shipping\Data\TrackingData;
use AIArmada\Shipping\Data\TrackingStatus;
use AIArmada\Shipping\Drivers\ManualShippingDriver;
use AIArmada\Shipping\Drivers\ZoneBasedShippingDriver;
use AIArmada\Shipping\Enums\ShipmentOperationStatus;
use AIArmada\Shipping\Features\Rates\Models\ShippingRate;
use AIArmada\Shipping\Features\Rates\Models\ShippingZone;
use AIArmada\Shipping\Features\Rates\Queries\RateShoppingEngine;
use AIArmada\Shipping\Features\Rates\Queries\ShippingZoneResolver;
use AIArmada\Shipping\Features\Returns\Api\ApproveReturn;
use AIArmada\Shipping\Features\Returns\Models\ReturnAuthorization;
use AIArmada\Shipping\Features\Returns\States\RmaExpired;
use AIArmada\Shipping\Features\Shipments\Actions\CancelShipment;
use AIArmada\Shipping\Features\Shipments\Actions\OperateStoredShipment;
use AIArmada\Shipping\Features\Shipments\Actions\OrderFulfillmentHandler;
use AIArmada\Shipping\Features\Shipments\Actions\ReconcileShipmentOperation;
use AIArmada\Shipping\Features\Shipments\Actions\ShipmentService;
use AIArmada\Shipping\Features\Shipments\Actions\TrackingAggregator;
use AIArmada\Shipping\Features\Shipments\Models\Shipment;
use AIArmada\Shipping\Features\Shipments\Models\ShipmentOperation;
use AIArmada\Shipping\Features\Shipments\Queries\FindReturnShipment;
use AIArmada\Shipping\Features\Shipments\States\Cancelled;
use AIArmada\Shipping\Features\Shipments\States\InTransit;
use AIArmada\Shipping\Features\Shipments\States\Pending;
use AIArmada\Shipping\Features\Shipments\States\Shipped;
use AIArmada\Shipping\ShippingManager;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Str;

afterEach(function (): void {
    Mockery::close();
});

function auditShippingAddress(): AddressData
{
    return new AddressData(
        name: 'Audit Receiver',
        phone: '0123456789',
        line1: '1 Audit Street',
        city: 'Kuala Lumpur',
        state: 'Selangor',
        postcode: '50000',
        country: 'MY',
    );
}

function auditShippingZone(): ShippingZone
{
    return ShippingZone::query()->create([
        'name' => 'Audit Zone',
        'code' => 'AUDIT-' . uniqid(),
        'type' => 'country',
        'countries' => ['MY'],
        'active' => true,
    ]);
}

function auditShippingOrder(array $attributes = []): Order
{
    $order = Order::factory()->create(array_merge([
        'status' => Processing::class,
        'currency' => 'MYR',
        'subtotal' => 10000,
        'shipping_total' => 0,
        'tax_total' => 0,
        'grand_total' => 10000,
    ], $attributes));

    $address = Address::create([
        'line1' => '1 Audit Street',
        'city' => 'Kuala Lumpur',
        'state' => 'Selangor',
        'postcode' => '50000',
        'country_code' => 'MY',
        'metadata' => [
            Order::ADDRESS_CONTACT_METADATA_KEY => [
                'first_name' => 'Audit',
                'last_name' => 'Receiver',
                'phone' => '0123456789',
                'email' => 'audit@example.com',
            ],
        ],
    ]);
    $order->attachAddress($address, type: 'shipping', isPrimary: true);

    return $order->fresh();
}

it('charges per-item shipping rates for the requested item count', function (): void {
    $zone = auditShippingZone();
    $rate = ShippingRate::query()->create([
        'zone_id' => $zone->id,
        'method_code' => 'standard',
        'name' => 'Per Item',
        'calculation_type' => 'per_item',
        'base_rate' => 300,
        'per_unit_rate' => 100,
        'active' => true,
    ]);
    $packages = [new PackageData(weight: 1000)];

    $quotes = app(ShippingZoneResolver::class)->quote(auditShippingAddress(), $packages, 10000, 3, 'MYR');
    $driver = new ZoneBasedShippingDriver(app(ShippingZoneResolver::class), ['currency' => 'MYR']);
    $driverQuotes = $driver->getRates(auditShippingAddress(), auditShippingAddress(), $packages, ['item_count' => 3]);

    expect($rate->calculateRate($packages, 0, 3))->toBe(500)
        ->and($quotes[0]->rate)->toBe(500)
        ->and($driverQuotes[0]->rate)->toBe(500);
});

it('falls back to sequential carrier fetch when concurrent fan-out fails', function (): void {
    config(['shipping.owner.enabled' => false, 'shipping.rate_shopping.cache_ttl' => 0]);
    $healthy = Mockery::mock(ShippingDriverInterface::class);
    $healthy->shouldReceive('servicesDestination')->andReturnTrue();
    $healthy->shouldReceive('getRates')->andReturn([
        new RateQuoteData(carrier: 'healthy', service: 'standard', rate: 500, currency: 'MYR', estimatedDays: 2),
    ]);

    $broken = Mockery::mock(ShippingDriverInterface::class);
    $broken->shouldReceive('servicesDestination')->andReturnTrue();
    $broken->shouldReceive('getRates')->andThrow(new RuntimeException('Carrier failed'));

    $manager = Mockery::mock(ShippingManager::class);
    $manager->shouldReceive('getAvailableDrivers')->andReturn(['healthy', 'broken']);
    $manager->shouldReceive('hasDriver')->with('healthy')->andReturnTrue();
    $manager->shouldReceive('hasDriver')->with('broken')->andReturnTrue();
    $manager->shouldReceive('driver')->with('healthy')->andReturn($healthy);
    $manager->shouldReceive('driver')->with('broken')->andReturn($broken);

    Concurrency::shouldReceive('run')->once()->andThrow(new RuntimeException('Process timed out'));

    $engine = new RateShoppingEngine($manager, ['cache_ttl' => 0, 'circuit_failure_threshold' => 0]);
    $rates = $engine->getAllRates(auditShippingAddress(), auditShippingAddress(), [new PackageData(weight: 1000)]);

    expect($rates)->toHaveCount(1)
        ->and($rates[0]->carrier)->toBe('healthy');
});

it('makes non-package fulfillment idempotent and rejects terminal orders', function (): void {
    config(['orders.owner.enabled' => false, 'orders.owner.auto_assign_on_create' => false, 'shipping.owner.enabled' => false]);

    $driver = Mockery::mock(ShippingDriverInterface::class);
    $driver->shouldReceive('createShipment')->once()->andReturn(CarrierOperationResult::succeeded('AUDIT-TRACK', 'AUDIT-REF'));
    app(ShippingManager::class)->extend('audit-carrier', fn () => $driver);
    config(['shipping.drivers.audit-carrier' => ['driver' => 'audit-carrier']]);

    $order = auditShippingOrder();
    $handler = app(FulfillmentHandler::class);
    $first = $handler->createShipment((string) $order->getKey(), ['carrier' => 'audit-carrier', 'service' => 'standard']);
    $second = $handler->createShipment((string) $order->getKey(), ['carrier' => 'audit-carrier', 'service' => 'standard']);

    expect($first['success'])->toBeTrue()
        ->and($second['success'])->toBeTrue()
        ->and($second['shipment_id'])->toBe($first['shipment_id'])
        ->and($second['tracking_number'])->toBe('AUDIT-TRACK')
        ->and(Shipment::query()->where('shippable_type', $order->getMorphClass())->where('shippable_id', $order->getKey())->count())->toBe(1);

    $canceled = auditShippingOrder(['status' => Canceled::class]);
    $canceledResult = $handler->createShipment((string) $canceled->getKey(), ['carrier' => 'audit-carrier']);

    expect($canceledResult['success'])->toBeFalse()
        ->and($canceledResult['error'])->toContain('no longer be shipped')
        ->and(Shipment::query()->where('shippable_id', $canceled->getKey())->count())->toBe(0);
});

it('rejects invalid carriers before persisting a shipment and keys retries by carrier', function (): void {
    config(['orders.owner.enabled' => false, 'orders.owner.auto_assign_on_create' => false, 'shipping.owner.enabled' => false]);
    $order = auditShippingOrder();
    $handler = app(FulfillmentHandler::class);

    $invalid = $handler->createShipment((string) $order->getKey(), ['carrier' => 'missing-carrier']);

    expect($invalid['success'])->toBeFalse()
        ->and($invalid['error'])->toContain('Unknown shipping carrier')
        ->and(Shipment::query()->where('shippable_id', $order->getKey())->count())->toBe(0);

    $driver = Mockery::mock(ShippingDriverInterface::class);
    $driver->shouldReceive('createShipment')->once()->andReturn(CarrierOperationResult::succeeded('AUDIT-CARRIER-TRACK'));
    app(ShippingManager::class)->extend('audit-valid', fn () => $driver);
    config(['shipping.drivers.audit-valid' => ['driver' => 'audit-valid']]);

    $result = $handler->createShipment((string) $order->getKey(), ['carrier' => 'audit-valid', 'service' => 'express']);

    expect($result['success'])->toBeTrue();

    $shipment = Shipment::query()->findOrFail($result['shipment_id']);
    $expectedKey = hash('sha256', json_encode([
        'carrier' => 'audit-valid',
        'service' => 'express',
        'package_units' => null,
    ], JSON_THROW_ON_ERROR));

    expect($shipment->metadata['fulfillment_key'])->toBe($expectedKey);
});

it('passes order totals, item counts, currency and origin to rate requests', function (): void {
    config(['orders.owner.enabled' => false, 'orders.owner.auto_assign_on_create' => false, 'shipping.owner.enabled' => false]);
    $order = auditShippingOrder(['grand_total' => 12345, 'currency' => 'USD']);
    $order->items()->create([
        'name' => 'Item',
        'quantity' => 4,
        'unit_price' => 2500,
        'currency' => 'USD',
        'metadata' => ['weight' => 500],
    ]);

    $captured = null;
    $driver = Mockery::mock(ShippingDriverInterface::class);
    $driver->shouldReceive('servicesDestination')->andReturnTrue();
    $driver->shouldReceive('getRates')
        ->once()
        ->withArgs(function ($origin, $destination, $packages, $options) use (&$captured): bool {
            $captured = $options;

            return true;
        })
        ->andReturn([
            new RateQuoteData(carrier: 'audit', service: 'standard', rate: 500, currency: 'USD', estimatedDays: 2),
        ]);

    $manager = Mockery::mock(ShippingManager::class);
    $manager->shouldReceive('getAvailableDrivers')->andReturn(['audit']);
    $manager->shouldReceive('driver')->with('audit')->andReturn($driver);
    app()->instance(FulfillmentHandler::class, new OrderFulfillmentHandler($manager, app(ShipmentService::class)));

    $rates = app(FulfillmentHandler::class)->getRates((string) $order->getKey());

    expect($captured)->toMatchArray([
        'cart_total' => 12345,
        'item_count' => 4,
        'currency' => 'USD',
    ])->and($rates)->toHaveCount(1);
});

it('honors requested and configured default currencies in quotes and shipments', function (): void {
    config(['shipping.defaults.currency' => 'SGD']);
    $origin = auditShippingAddress();
    $destination = auditShippingAddress();
    $packages = [new PackageData(weight: 1000)];

    $manual = new ManualShippingDriver;
    expect($manual->getRates($origin, $destination, $packages, ['currency' => 'USD'])[0]->currency)->toBe('USD')
        ->and($manual->getRates($origin, $destination, $packages)[0]->currency)->toBe('SGD');

    config(['shipping.owner.enabled' => false]);
    $data = new ShipmentData(
        reference: 'AUDIT-CURRENCY',
        carrierCode: 'manual',
        serviceCode: 'standard',
        origin: $origin,
        destination: $destination,
    );
    $shipment = app(ShipmentService::class)->create($data);

    expect($shipment->currency)->toBe('SGD')
        ->and(Shipment::query()->create([
            'reference' => 'AUDIT-CURRENCY-MODEL',
            'carrier_code' => 'manual',
            'origin_address' => ['name' => 'Origin'],
            'destination_address' => ['name' => 'Dest'],
        ])->currency)->toBe('SGD');
});

it('recovers unknown shipment operations through reconciliation', function (): void {
    $manager = Mockery::mock(ShippingManager::class);
    $manager->shouldReceive('driver')->with('manual')->andReturnUsing(fn () => new ManualShippingDriver);
    app()->instance(ShippingManager::class, $manager);

    $canceledShipment = Shipment::query()->create([
        'reference' => 'AUDIT-RECONCILE-CANCEL',
        'carrier_code' => 'manual',
        'tracking_number' => 'MAN-CANCEL-1',
        'status' => Pending::class,
        'origin_address' => ['name' => 'Origin'],
        'destination_address' => ['name' => 'Dest'],
    ]);
    $cancelOperation = ShipmentOperation::query()->create([
        'shipment_id' => $canceledShipment->id,
        'operation_type' => 'cancel',
        'status' => ShipmentOperationStatus::Unknown->value,
        'operation_started_at' => now(),
    ]);

    $cancelResult = ReconcileShipmentOperation::run($cancelOperation);

    expect($cancelResult->success)->toBeTrue()
        ->and($cancelOperation->refresh()->status())->toBe(ShipmentOperationStatus::Succeeded);

    $canceled = app(CancelShipment::class)->handle($canceledShipment->fresh());
    expect($canceled->status)->toBeInstanceOf(Cancelled::class);

    $createShipment = Shipment::query()->create([
        'reference' => 'AUDIT-RECONCILE-CREATE',
        'carrier_code' => 'manual',
        'status' => Pending::class,
        'origin_address' => ['name' => 'Origin'],
        'destination_address' => ['name' => 'Dest'],
    ]);
    $createOperation = ShipmentOperation::query()->create([
        'shipment_id' => $createShipment->id,
        'operation_type' => 'create',
        'status' => ShipmentOperationStatus::Unknown->value,
        'operation_started_at' => now(),
    ]);

    $createResult = ReconcileShipmentOperation::run($createOperation);

    expect($createResult->success)->toBeFalse()
        ->and($createOperation->refresh()->status())->toBe(ShipmentOperationStatus::Failed);
});

it('expires stale return authorizations and stops them blocking new returns', function (): void {
    config(['orders.owner.enabled' => false, 'shipping.owner.enabled' => false]);
    $rma = ReturnAuthorization::query()->create([
        'type' => 'refund',
        'reason' => 'defective',
        'status' => 'pending',
        'expires_at' => now()->subDay(),
    ]);

    expect($rma->isExpired())->toBeTrue()
        ->and(fn () => app(ApproveReturn::class)->execute($rma->id))
        ->toThrow(RuntimeException::class, 'has expired');

    expect($rma->fresh()->status)->toBeInstanceOf(RmaExpired::class);
});

it('falls back to the base rate when no table tier matches', function (): void {
    $zone = auditShippingZone();
    $rate = ShippingRate::query()->create([
        'zone_id' => $zone->id,
        'method_code' => 'table',
        'name' => 'Table Rate',
        'calculation_type' => 'table',
        'base_rate' => 500,
        'rate_table' => [
            ['min_weight' => 0, 'max_weight' => 1000, 'rate' => 300],
            ['min_weight' => 5000, 'max_weight' => 10000, 'rate' => 900],
        ],
    ]);

    expect($rate->calculateRate([new PackageData(weight: 3000)]))->toBe(500);
});

it('omits package units from unshipped and cancelled shipments', function (): void {
    config(['shipping.owner.enabled' => false]);
    $shipment = Shipment::query()->create([
        'reference' => 'AUDIT-RETURN-UNITS',
        'carrier_code' => 'manual',
        'status' => Pending::class,
        'origin_address' => ['name' => 'Origin'],
        'destination_address' => ['name' => 'Dest'],
    ]);
    $shipment->items()->create([
        'name' => 'Package component',
        'quantity' => 1,
        'weight' => 100,
        'package_unit_ordinal' => 1,
        'order_item_id' => (string) Str::uuid(),
    ]);

    $reader = app(FindReturnShipment::class);
    expect($reader->packageLines((string) $shipment->id))->toBe([]);

    $shipment->forceFill(['shipped_at' => now(), 'status' => Shipped::class])->save();
    expect($reader->packageLines((string) $shipment->id))->toHaveCount(1);

    $shipment->forceFill(['status' => Cancelled::class])->save();
    expect($reader->packageLines((string) $shipment->id))->toBe([]);
});

it('stamps tracking sync attempts and rejects unsupported carriers explicitly', function (): void {
    config(['shipping.owner.enabled' => false]);
    $shipment = Shipment::query()->create([
        'reference' => 'AUDIT-TRACKING',
        'carrier_code' => 'unsupported',
        'tracking_number' => 'TRACK-AUDIT-1',
        'status' => InTransit::class,
        'origin_address' => ['name' => 'Origin'],
        'destination_address' => ['name' => 'Dest'],
    ]);

    $driver = Mockery::mock(ShippingDriverInterface::class);
    $driver->shouldReceive('supports')->with(DriverCapability::Tracking)->andReturnFalse();
    $manager = Mockery::mock(ShippingManager::class);
    $manager->shouldReceive('driver')->with('unsupported')->andReturn($driver);
    app()->instance(ShippingManager::class, $manager);
    $aggregator = new TrackingAggregator($manager);

    $synced = $aggregator->syncTracking($shipment);

    expect($synced->last_tracking_sync)->not->toBeNull();
    expect(fn () => app(OperateStoredShipment::class)->syncTracking((string) $shipment->id))
        ->toThrow(DomainException::class, 'does not support tracking');

    $manualShipment = Shipment::query()->create([
        'reference' => 'AUDIT-TRACKING-MANUAL',
        'carrier_code' => 'manual',
        'tracking_number' => 'MAN-AUDIT-1',
        'status' => InTransit::class,
        'origin_address' => ['name' => 'Origin'],
        'destination_address' => ['name' => 'Dest'],
    ]);
    $manualDriver = new ManualShippingDriver;
    expect($manualDriver->supports(DriverCapability::Tracking))->toBeTrue()
        ->and($manualDriver->track('MAN-AUDIT-1'))->toBeInstanceOf(TrackingData::class)
        ->and($manualDriver->track('MAN-AUDIT-1')->status)->toBe(TrackingStatus::AwaitingPickup);
});
