<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Inventory\Features\Stock\Models\InventoryMovement;
use AIArmada\Orders\Contracts\OrderFulfillment;
use AIArmada\Orders\Contracts\OrderRefunds;
use AIArmada\Orders\Contracts\PackageReturnVerifier;
use AIArmada\Orders\Data\ReturnedPackageUnit;
use AIArmada\Orders\Enums\PaymentStatus;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Orders\States\Processing;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\Variant;
use AIArmada\Shipping\Contracts\ShippingDriverInterface;
use AIArmada\Shipping\Data\CarrierOperationResult;
use AIArmada\Shipping\Data\ShipmentData;
use AIArmada\Shipping\Data\ShipmentItemData;
use AIArmada\Shipping\Features\Returns\Actions\PackageReturns;
use AIArmada\Shipping\Features\Returns\Api\ApproveReturn;
use AIArmada\Shipping\Features\Returns\Api\PackageReturnWorkflow;
use AIArmada\Shipping\Features\Returns\Api\RejectReturn;
use AIArmada\Shipping\Features\Returns\Models\ReturnAuthorization;
use AIArmada\Shipping\Features\Returns\States\RmaCompleted;
use AIArmada\Shipping\Features\Shipments\Actions\OrderFulfillmentHandler;
use AIArmada\Shipping\Features\Shipments\Actions\ShipmentService;
use AIArmada\Shipping\Features\Shipments\Models\Shipment;
use AIArmada\Shipping\Features\Shipments\Models\ShipmentItem;
use AIArmada\Shipping\ShippingManager;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

beforeEach(function (): void {
    config([
        'orders.owner.enabled' => false,
        'orders.owner.auto_assign_on_create' => false,
        'shipping.owner.enabled' => false,
        'products.owner.enabled' => false,
        'inventory.owner.enabled' => false,
    ]);
});

/** @return array{Order, OrderItem, Variant, Product} */
function orderWithPackageUnits(string $status = Processing::class): array
{
    $parent = Product::factory()->create(['name' => 'Frozen first component']);
    $first = Variant::factory()->for($parent)->create();
    $second = Product::factory()->create(['name' => 'Frozen second component']);
    $snapshot = fn (Product | Variant $product, int $quantity): array => [
        'product_id' => $product instanceof Variant ? $product->product_id : $product->id,
        'variant_id' => $product instanceof Variant ? $product->id : null,
        'inventoryable_type' => $product->getMorphClass(),
        'inventoryable_id' => $product->id,
        'quantity' => $quantity,
        'sku' => $product->sku,
        'name' => $product instanceof Variant ? $parent->name : $product->name,
        'weight' => 100,
        'dimensions' => null,
        'requires_shipping' => true,
        'tracks_inventory' => true,
    ];

    $order = Order::factory()->create([
        'status' => $status,
        'subtotal' => 2000,
        'discount_total' => 101,
        'tax_total' => 99,
        'shipping_total' => 500,
        'grand_total' => 2498,
    ]);
    $order->payments()->create([
        'gateway' => 'manual',
        'status' => PaymentStatus::Completed,
        'amount' => 2498,
        'currency' => 'MYR',
    ]);
    $order->attachAddress(Address::create([
        'line1' => '456 Shipping Road',
        'city' => 'Johor Bahru',
        'state' => 'Johor',
        'postcode' => '80000',
        'country_code' => 'MY',
    ]), type: 'shipping', isPrimary: true);

    $item = $order->items()->create([
        'name' => 'Package',
        'quantity' => 2,
        'unit_price' => 1000,
        'discount_amount' => 101,
        'tax_amount' => 99,
        'total' => 1998,
        'metadata' => ['components' => [$snapshot($first, 2), $snapshot($second, 1)]],
    ]);

    return [$order, $item, $first, $second];
}

function shipPackageUnit(Order $order, OrderItem $item, int $ordinal, array $extra = []): Shipment
{
    $result = app(OrderFulfillmentHandler::class)->createShipment((string) $order->getKey(), $extra + [
        'carrier' => 'manual',
        'package_units' => [$item->id => [$ordinal]],
    ]);

    expect($result['error'])->toBeNull();

    return Shipment::query()->findOrFail($result['shipment_id']);
}

it('ships complete units separately and keeps multiple parcels in the same shipment', function (): void {
    [$order, $item, $first] = orderWithPackageUnits();
    $first->product()->firstOrFail()->update(['name' => 'Changed after purchase']);

    $shipment = shipPackageUnit($order, $item, 2, ['parcels' => [['weight' => 200], ['weight' => 100]]]);
    expect($shipment->package_count)->toBe(2)
        ->and($shipment->items()->orderBy('package_component_index')->pluck('quantity')->all())->toBe([2, 1])
        ->and($shipment->items()->orderBy('package_component_index')->first()->name)->toBe('Frozen first component')
        ->and($shipment->items()->pluck('package_unit_ordinal')->unique()->values()->all())->toBe([2])
        ->and(shipPackageUnit($order, $item, 2)->id)->toBe($shipment->id);

    expect(fn () => app(OrderFulfillment::class)->ship((string) $order->getKey(), 'Manual', 'unlinked'))
        ->toThrow(DomainException::class, 'Use an order shipment');

    app(OrderFulfillment::class)->ship((string) $order->getKey(), 'Manual', $shipment->tracking_number, $shipment->id);
    expect($order->refresh()->isShipped())->toBeFalse();

    $overlap = app(OrderFulfillmentHandler::class)->createShipment((string) $order->getKey(), ['package_units' => [$item->id => [1, 2]]]);
    expect($overlap['success'])->toBeFalse()
        ->and($overlap['error'])->toContain('already assigned');

    $other = shipPackageUnit($order, $item, 1);
    expect($other->id)->not->toBe($shipment->id);
    app(OrderFulfillment::class)->ship((string) $order->getKey(), 'Manual', $other->tracking_number, $other->id);
    expect($order->refresh()->isShipped())->toBeTrue();
});

it('rejects an incomplete package shipment at the shipment service boundary', function (): void {
    [$order, $item] = orderWithPackageUnits();
    $shipment = shipPackageUnit($order, $item, 1);

    expect(fn () => app(ShipmentService::class)->create(ShipmentData::from([
        'reference' => 'partial-package',
        'carrierCode' => 'manual',
        'serviceCode' => 'standard',
        'origin' => $shipment->origin_address,
        'destination' => $shipment->destination_address,
        'shippableType' => $order->getMorphClass(),
        'shippableId' => $order->id,
        'items' => [new ShipmentItemData(
            name: 'Only one component',
            quantity: 2,
            orderItemId: $item->id,
            packageUnitOrdinal: 2,
            packageComponentIndex: 0,
        )],
    ]), $order->owner_id, $order->owner_type))->toThrow(DomainException::class, 'All components');
});

it('requires the complete inspected unit and settles its net price and tax exactly once', function (): void {
    [$order, $item, $first, $second] = orderWithPackageUnits();
    $shipment = shipPackageUnit($order, $item, 1);
    $returns = app(PackageReturns::class);
    $rma = $returns->request($shipment->id, $item->id, 1, 'defective');

    expect($returns->request($shipment->id, $item->id, 1, 'defective')->id)->toBe($rma->id);
    expect(fn () => $returns->request($shipment->id, $item->id, 2, 'defective'))->toThrow(DomainException::class);
    $refund = app(OrderRefunds::class);
    $metadata = ['return_authorization_id' => $rma->id];
    $verifier = app(PackageReturnVerifier::class);

    expect(fn () => $verifier->receivedUnit($order->id, $rma->id))->toThrow(DomainException::class);
    expect(fn () => $refund->processRefund($order->id, 1000, 'refund-1', 'Return', $metadata))->toThrow(DomainException::class);
    expect(fn () => $refund->createPendingRefund($order->id, 1000, 'refund-1', 'Return'))->toThrow(DomainException::class, 'authorization');

    app(ApproveReturn::class)->execute($rma->id);
    $lines = $rma->items()->get();
    $inspection = $lines->mapWithKeys(fn ($line): array => [$line->id => [
        'quantity' => $line->quantity_requested,
        'condition' => $line->quantity_requested === 2 ? 'mixed' : 'damaged',
        'restock_quantity' => $line->quantity_requested === 2 ? 1 : 0,
    ]])->all();

    $partial = $inspection;
    $partial[array_key_first($partial)]['quantity'] = 0;
    expect(fn () => $returns->receive($rma, $partial))->toThrow(DomainException::class, 'received and inspected')
        ->and(InventoryMovement::query()->where('reason', $rma->rma_number)->exists())->toBeFalse();

    $returns->receive($rma, $inspection);
    $returns->receive($rma, $inspection);

    $verified = $verifier->receivedUnit($order->id, $rma->id);
    expect($verified)->toBeInstanceOf(ReturnedPackageUnit::class)
        ->and($verified->orderItemId)->toBe($item->id)
        ->and($verified->ordinal)->toBe(1);
    expect(fn () => $verifier->receivedUnit(Order::factory()->create()->id, $rma->id))
        ->toThrow(DomainException::class, 'on this order');

    $movements = InventoryMovement::query()->where('reason', $rma->rma_number)->get();
    expect($movements)->toHaveCount(1)
        ->and($movements->first()->inventoryable_id)->toBe($first->id)
        ->and($movements->first()->inventoryable_type)->toBe($first->getMorphClass())
        ->and($movements->first()->quantity)->toBe(1)
        ->and($movements->first()->inventoryable_id)->not->toBe($second->id);

    expect(fn () => $returns->complete($rma))->toThrow(DomainException::class, 'Settle');
    expect(fn () => $refund->createPendingRefund($order->id, 999, 'wrong-amount', 'Return', $metadata))->toThrow(DomainException::class, 'remaining net paid');

    $pending = $refund->createPendingRefund($order->id, 1000, 'refund-1', 'Return', $metadata)[0];
    expect($refund->createPendingRefund($order->id, 1000, 'refund-1', 'Return', $metadata)[0])->toBe($pending)
        ->and($order->refunds()->findOrFail($pending)->metadata['package_unit'])->toEqual(['order_item_id' => $item->id, 'ordinal' => 1]);
    expect(fn () => $refund->createPendingRefund($order->id, 1000, 'refund-again', 'Return', $metadata))->toThrow(DomainException::class, 'already');
    $refund->completePendingRefund($pending, 'provider-refund-1');
    $refund->completePendingRefund($pending, 'provider-refund-1');

    expect($returns->complete($rma)->status)->toBeInstanceOf(RmaCompleted::class)
        ->and($returns->complete($rma)->status)->toBeInstanceOf(RmaCompleted::class)
        ->and($order->fresh()->getTotalRefunded())->toBe(1000)
        ->and($order->refunds()->count())->toBe(1);
});

it('drives a package return through the public workflow API', function (): void {
    [$order, $item] = orderWithPackageUnits();
    $shipment = shipPackageUnit($order, $item, 1);
    $workflow = app(PackageReturnWorkflow::class);

    $rmaId = $workflow->request($shipment->id, $item->id, 1, 'damaged');
    app(ApproveReturn::class)->execute($rmaId);
    $rma = ReturnAuthorization::query()->findOrFail($rmaId);
    $inspection = $rma->items()->get()->mapWithKeys(fn ($line): array => [$line->id => [
        'quantity' => $line->quantity_requested,
        'condition' => 'damaged',
    ]])->all();

    $workflow->receive($rmaId, $inspection);

    $refund = app(OrderRefunds::class);
    $pending = $refund->createPendingRefund($order->id, 1000, 'workflow-refund-1', 'Return', [
        'return_authorization_id' => $rmaId,
    ])[0];
    $refund->completePendingRefund($pending, 'provider-workflow-refund-1');

    expect(ReturnAuthorization::query()->findOrFail($workflow->complete($rmaId))->isCompleted())->toBeTrue()
        ->and($order->fresh()->getTotalRefunded())->toBe(1000);
});

it('rejects a package return without approving its items', function (): void {
    [$order, $item] = orderWithPackageUnits();
    $shipment = shipPackageUnit($order, $item, 1);
    $rma = app(PackageReturns::class)->request($shipment->id, $item->id, 1, 'damaged');

    app(RejectReturn::class)->execute($rma->id, 'Outside window');

    $rejected = ReturnAuthorization::query()->findOrFail($rma->id);
    expect($rejected->isRejected())->toBeTrue()
        ->and($rejected->rejected_at)->not->toBeNull()
        ->and($rejected->items()->firstOrFail()->quantity_approved)->toBe(0);
});

it('prevents a standalone return from referencing only one package component', function (): void {
    [$order, $item] = orderWithPackageUnits();
    $shipment = shipPackageUnit($order, $item, 1);
    $rma = ReturnAuthorization::create(['original_shipment_id' => $shipment->id, 'type' => 'refund', 'reason' => 'damaged']);

    expect(fn () => $rma->items()->create([
        'original_item_id' => $shipment->items()->firstOrFail()->id,
        'original_item_type' => new ShipmentItem()->getMorphClass(),
        'name' => 'Only one component',
    ]))->toThrow(DomainException::class, 'complete package unit');
});

it('reuses the same shipment after a definite carrier failure and blocks an ambiguous retry', function (): void {
    [$order, $item] = orderWithPackageUnits();
    $driver = Mockery::mock(ShippingDriverInterface::class);
    $reference = null;
    $driver->shouldReceive('createShipment')->once()->andReturnUsing(function (ShipmentData $data) use (&$reference) {
        $reference = $data->reference;

        return CarrierOperationResult::failed('Carrier refused the request.');
    });
    $driver->shouldReceive('createShipment')->once()->andReturnUsing(function (ShipmentData $data) use (&$reference) {
        expect($data->reference)->toBe($reference);

        return CarrierOperationResult::succeeded('TRACK-RETRY');
    });
    $driver->shouldReceive('createShipment')->once()->andReturn(CarrierOperationResult::unknown('Carrier timed out.'));
    app(ShippingManager::class)->extend('package-retry', fn () => $driver);
    config(['shipping.drivers.package-retry' => ['driver' => 'package-retry']]);

    $handler = app(OrderFulfillmentHandler::class);
    $selection = ['carrier' => 'package-retry', 'package_units' => [$item->id => [1]]];
    expect($handler->createShipment((string) $order->getKey(), $selection)['error'])->toContain('Carrier refused');
    expect($handler->createShipment((string) $order->getKey(), $selection)['tracking_number'])->toBe('TRACK-RETRY')
        ->and(Shipment::query()->where('shippable_id', $order->id)->count())->toBe(1);

    $selection['package_units'][$item->id] = [2];
    expect($handler->createShipment((string) $order->getKey(), $selection)['error'])->toContain('Carrier timed out');
    expect($handler->createShipment((string) $order->getKey(), $selection)['error'])->toContain('Reconcile')
        ->and(Shipment::query()->where('shippable_id', $order->id)->count())->toBe(2);
});

it('rejects a package return or refund when the current owner owns a different order', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    config(['orders.owner.enabled' => true, 'orders.owner.auto_assign_on_create' => true, 'shipping.owner.enabled' => true]);

    [$shipment, $order, $item, $rma] = OwnerContext::withOwner($owner, function (): array {
        [$order, $item] = orderWithPackageUnits();
        $shipment = shipPackageUnit($order, $item, 1);
        $rma = app(PackageReturns::class)->request($shipment->id, $item->id, 1, 'damaged');

        return [$shipment, $order, $item, $rma];
    });

    OwnerContext::withOwner($other, function () use ($shipment, $order, $item, $rma): void {
        expect(ReturnAuthorization::query()->find($rma->id))->toBeNull()
            ->and(Shipment::query()->find($shipment->id))->toBeNull();
        expect(fn () => app(PackageReturns::class)->request($shipment->id, $item->id, 1, 'damaged'))
            ->toThrow(AuthorizationException::class);
        expect(fn () => app(OrderRefunds::class)->processRefund($order->id, 1000, 'foreign-refund', 'Return', [
            'return_authorization_id' => $rma->id,
        ]))->toThrow(ModelNotFoundException::class);
    });
});

it('retries only the unsettled part when a package refund spans multiple payments', function (): void {
    [$order, $item] = orderWithPackageUnits();
    $order->payments()->firstOrFail()->forceFill(['amount' => 600, 'created_at' => now()->subSecond()])->save();
    $order->payments()->create(['gateway' => 'manual', 'status' => PaymentStatus::Completed, 'amount' => 1898, 'currency' => 'MYR']);
    $shipment = shipPackageUnit($order, $item, 1);
    $returns = app(PackageReturns::class);
    $rma = $returns->request($shipment->id, $item->id, 1, 'damaged');
    app(ApproveReturn::class)->execute($rma->id);
    $rma->refresh();
    $inspection = $rma->items()->get()->mapWithKeys(fn ($line): array => [$line->id => [
        'quantity' => $line->quantity_approved,
        'condition' => 'damaged',
    ]])->all();
    $returns->receive($rma, $inspection);

    $refund = app(OrderRefunds::class);
    $metadata = ['return_authorization_id' => $rma->id];
    $parts = $refund->createPendingRefund($order->id, 1000, 'split-refund', 'Return', $metadata);
    expect($parts)->toHaveCount(2);
    $refund->completePendingRefund($parts[0], 'settled-first-payment');
    $refund->failPendingRefund($parts[1], 'Payment provider declined');

    expect(fn () => $refund->createPendingRefund($order->id, 1000, 'retry-full', 'Return', $metadata))
        ->toThrow(DomainException::class, 'remaining net paid');
    $retry = $refund->createPendingRefund($order->id, $order->refunds()->findOrFail($parts[1])->amount, 'retry-balance', 'Return', $metadata)[0];
    $refund->completePendingRefund($retry, 'settled-second-payment');

    expect($returns->complete($rma)->isCompleted())->toBeTrue()
        ->and($order->refresh()->getTotalRefunded())->toBe(1000);
});
