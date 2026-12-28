---
title: Usage
---

# Usage

## Canonical API: Actions

The primary API surface is the **Action** classes. Each Action is a self-contained unit of work that can be called standalone via `::run()` or composed into workflows.

### Receiving Inventory

```php
use AIArmada\Inventory\Features\Stock\Actions\ReceiveInventory;

// Basic receive
ReceiveInventory::run($product, $locationId, quantity: 100);

// With options
ReceiveInventory::run($product, $locationId, quantity: 100, reason: 'PO-2024-001');
```

### Shipping Inventory

```php
use AIArmada\Inventory\Features\Stock\Actions\ShipInventory;

ShipInventory::run($product, $locationId, quantity: 10, reference: 'ORD-2024-001');
```

### Transferring Between Locations

```php
use AIArmada\Inventory\Features\Stock\Actions\TransferInventory;

TransferInventory::run(
    $product,
    fromLocationId: $warehouseA->id,
    toLocationId: $warehouseB->id,
    quantity: 25,
    note: 'TRF-001',
);
```

### Adjusting Inventory to a Specific Quantity

```php
use AIArmada\Inventory\Features\Stock\Actions\AdjustInventory;

// Set stock to exact count
AdjustInventory::run($product, $locationId, newQuantity: 50, reason: 'Stock count reconciliation');
```

### Stock Allocation & Commitment

```php
use AIArmada\Inventory\Features\Reservations\Actions\AllocateStock;
use AIArmada\Inventory\Features\Reservations\Actions\CommitStock;
use AIArmada\Inventory\Features\Reservations\Actions\ReleaseStock;

// Reserve stock for a cart
AllocateStock::run($product, quantity: 5, cartId: $cartId, ttlMinutes: 30);

// Commit on successful payment
CommitStock::run(cartId: $cartId, orderId: $orderId);

// Release if cart abandond
ReleaseStock::run($product, $cartId);
// Or release everything for a cart
ReleaseStock::make()->releaseAllForCart($cartId);
```

### Checkout Reservation Groups

The checkout-facing interface reserves inventory as a single group rather than per-item allocations. This gives the checkout flow a single reference for the entire cart.

```php
use AIArmada\Inventory\Contracts\CheckoutReservationServiceInterface;
use AIArmada\Inventory\Data\ReservationLine;

$reservation = app(CheckoutReservationServiceInterface::class);

// Reserve a group of lines (single reference for the whole cart)
$outcome = $reservation->reserve(
    reference: $cartId,
    lines: [
        new ReservationLine(productId: 'product-uuid', variantId: 'variant-uuid', quantity: 2),
        new ReservationLine(productId: 'product-uuid-2', quantity: 1),
    ],
    ttlSeconds: 900,
);
// $outcome->state === 'reserved'

// Commit on order placement
$reservation->commit($cartId, $orderId);
// $outcome->state === 'committed'

// Release on abandonment
$reservation->release($cartId);
// $outcome->state === 'released'

// Extend TTL
$reservation->extend($cartId, 1800);

// Check state
$outcome = $reservation->find($cartId);
```

Each group creates a durable `InventoryReservation` record that retains its terminal state after allocations are cleaned up. Duplicate active reservations for the same reference throw `ReservationReferenceConflict`.

### Scoped Capacity Reservations (non-warehouse)

Applications may sell time-windowed, limited resource capacity without creating
warehouse stock. The `ScopedCapacityReservationServiceInterface` handles
immutable resource+scope identities, atomic holds, expiry, release and commit.
It is independent of appointment, event, media and rental models.

```php
use AIArmada\Inventory\Contracts\ScopedCapacityReservationServiceInterface;
use AIArmada\Inventory\Data\ScopedCapacityLine;

$capacity = app(ScopedCapacityReservationServiceInterface::class);
$capacity->setCapacity('resource-id', '2026-12-01-morning', 100);

$capacity->reserve('checkout-123', [
    new ScopedCapacityLine('resource-id', '2026-12-01-morning', 12),
], ttlSeconds: 900);

$capacity->available('resource-id', '2026-12-01-morning'); // 88
$capacity->extend('checkout-123', ttlSeconds: 900);
$capacity->commit('checkout-123', 'order-123');
// Or, before commit: $capacity->release('checkout-123');
```

Pool rows are locked transactionally. The scope key isolates independent
windows, and different Buyables may compete for the same pool. A reference
cannot be reused for different lines after a reservation is created.
Expired holds release capacity when the pool is next accessed. Committed
capacity is consumed and cannot be released as an uncommitted hold.
Applications provision their own pools and choose scope identity; generic
inventory never interprets dates or booking business rules.

Use a shared cache-lock backend (Redis recommended) across all checkout
workers to serialize reference transitions. No booking has been created by
a read-only availability check or purchase context alone.

### Batch & Serial Operations

```php
use AIArmada\Inventory\Features\Traceability\Actions\CreateBatch;
use AIArmada\Inventory\Features\Traceability\Actions\RecordSerial;
use Carbon\CarbonImmutable;

// Create a batch/lot
CreateBatch::run($product, batchNumber: 'LOT-2024-001', locationId: $locationId, quantity: 500, expiresAt: CarbonImmutable::now()->addYear());

// Record a serial number
RecordSerial::run($product, serialNumber: 'SN-001-ABC', locationId: $locationId);
```

### Backorder Management

```php
use AIArmada\Inventory\Features\Backorders\Actions\CreateBackorder;
use AIArmada\Inventory\Features\Backorders\Actions\ResolveBackorder;

// Create a backorder
CreateBackorder::run($product, quantity: 20, orderId: $orderId, customerId: $customerId);

// Fulfill part of a backorder
ResolveBackorder::make()->fulfill($backorder, quantity: 10);

// Cancel a backorder
ResolveBackorder::make()->cancel($backorder, reason: 'Customer cancelled');

// Auto-fulfill from available stock
ResolveBackorder::make()->autoFulfill($product, $availableQuantity);
```

### Reorder Suggestions

```php
use AIArmada\Inventory\Features\Replenishment\Actions\ApproveReorderSuggestion;
use AIArmada\Inventory\Features\Replenishment\Actions\RejectReorderSuggestion;

ApproveReorderSuggestion::run($suggestion, userId: auth()->id());

RejectReorderSuggestion::run($suggestion, reason: 'Not enough budget');
```

### Check Low Inventory

```php
use AIArmada\Inventory\Features\Stock\Actions\CheckLowInventory;

// Returns true if stock is below reorder point and dispatches LowInventoryDetected event
CheckLowInventory::run($product, $level);
```

### Process Expired Batches

```php
use AIArmada\Inventory\Features\Traceability\Actions\ProcessExpiredBatches;

// Returns count of batches marked as expired
ProcessExpiredBatches::run();
```

### Valuation Snapshots

```php
use AIArmada\Inventory\Features\Valuation\Actions\CreateValuationSnapshot;
use AIArmada\Inventory\Enums\CostingMethod;

CreateValuationSnapshot::run(method: CostingMethod::Fifo);
```

> These Actions are the preferred orchestration path. The Facade examples below remain available as a public API for direct calls.

## Facade Operations

### Receiving Inventory

```php
use AIArmada\Inventory\Features\Stock\Facades\Inventory;

// Basic receive
Inventory::receive($product, $location->id, 100);

// With options — the 4th argument is a reason string, then note/userId
Inventory::receive(
    $product,
    100,
    $location->id,
    reason: 'PO-2024-001',
    note: 'BATCH-001',
    userId: (string) auth()->id(),
);
```

### Shipping Inventory

```php
// Basic ship
Inventory::ship($product, $location->id, 10);

// With options
Inventory::ship(
    $product,
    10,
    $location->id,
    reason: 'Order fulfillment',
    reference: 'ORD-2024-001',
    userId: (string) auth()->id(),
);
```

### Transferring Between Locations

```php
Inventory::transfer(
    $product,
    fromLocationId: $warehouseA->id,
    toLocationId: $warehouseB->id,
    quantity: 25,
    note: 'TRF-001',
);
```

### Adjusting Inventory

```php
// Set stock to an exact counted quantity
Inventory::adjust($product, newQuantity: 50, locationId: $location->id, reason: 'Stock count reconciliation');
```

### Checking Availability

```php
// Get availability by location
$availability = Inventory::getAvailability($product);
// ['location-uuid' => 80, 'another-location-uuid' => 45]

// Simple check
$hasStock = Inventory::hasInventory($product, 10);

// Using the trait on your model
$product->getTotalAvailable(); // 125
$product->hasInventory(10); // true
$product->hasInventory(200); // false

// Bulk totals for many models with one query (variant fan-out, carts)
$totals = Inventory::getAvailabilityForMany([$variantA, $variantB]);
// ['App\Models\Variant:uuid-a' => 12, 'App\Models\Variant:uuid-b' => 0]
```

## Allocations (Reservations)

### Cart Flow

```php
use AIArmada\Inventory\Features\Reservations\Facades\InventoryAllocation;

// 1. Allocate when adding to cart
InventoryAllocation::allocate($product, 5, $cartId, ttlMinutes: 30);

// 2. Check what's allocated
$allocations = InventoryAllocation::getAllocationsForCart($cartId);

// 3. Extend allocation if customer is still shopping
InventoryAllocation::extendAllocations($cartId, minutes: 15);

// 4a. Commit on successful payment
InventoryAllocation::commit($cartId);

// 4b. Or release if cart is abandoned
InventoryAllocation::releaseAllForCart($cartId);
```

### Manual Allocation Control

```php
// Allocate using the configured or product-specific strategy
$allocation = InventoryAllocation::allocate(
    $product, 
    10, 
    $cartId,
    ttlMinutes: 60
);

// Release specific allocation
InventoryAllocation::releaseAllocation($allocation->first());

// Get available quantity (considers allocations)
$available = InventoryAllocation::getTotalAvailable($product);
```

## Batch/Lot Tracking

### Creating Batches

```php
use AIArmada\Inventory\Features\Traceability\Persistence\BatchService;
use Carbon\CarbonImmutable;

$batchService = app(BatchService::class);

$batch = $batchService->createBatch(
    model: $product,
    locationId: $location->id,
    quantity: 500,
    batchNumber: 'LOT-2024-001',
    expiresAt: CarbonImmutable::now()->addYear(),
    unitCostMinor: 1200
);
```

### FEFO Allocation

```php
use AIArmada\Inventory\Features\Traceability\Persistence\BatchAllocationService;

$batchAllocationService = app(BatchAllocationService::class);

// Get FEFO allocation plan
$plan = $batchAllocationService->getFefoAllocationPlan($product, 100);
// [
//     'available' => true,
//     'total_available' => 500,
//     'requested' => 100,
//     'allocations' => [
//         ['batch_id' => 'uuid', 'batch_number' => 'LOT-2024-001', 'quantity' => 100, 'expires_at' => '2025-01-15'],
//     ]
// ]

// Actually allocate using FEFO
$allocations = $batchAllocationService->allocateFefo($product, 100);
$batchAllocationService->reserveBatches($allocations);

// On payment, commit
$batchAllocationService->commitBatches($allocations);
```

### Quarantine and Recall

```php
// Quarantine a batch
$batchService->quarantine($batch, 'Pending QC inspection');

// Release from quarantine
$batchService->releaseFromQuarantine($batch);

// Recall batches
$batchService->recallBatches([$batch], 'Product recall notice #123');
```

## Serial Number Tracking

### Registering Serials

```php
use AIArmada\Inventory\Features\Traceability\Persistence\SerialService;

$serialService = app(SerialService::class);

// Register single serial
$serial = $serialService->register(
    model: $product,
    serialNumber: 'SN-001-ABC',
    locationId: $location->id,
    batchId: $batch->id,
    unitCostMinor: 15000
);

// Bulk register
$serials = [];
foreach (['SN-001', 'SN-002', 'SN-003', 'SN-004', 'SN-005'] as $number) {
    $serials[] = $serialService->register($product, $number, $location->id);
}
```

### Serial Lifecycle

```php
use AIArmada\Inventory\Enums\SerialCondition;

// Reserve for order
$serialService->reserve($serial, $orderId);

// Mark as sold
$serialService->sell($serial, $orderId, $customerId);

// Customer returns
$serialService->processReturn($serial, $location->id, SerialCondition::Used, notes: 'Customer changed mind');

// Mark as disposed
$serialService->dispose($serial, 'Damaged beyond repair');
```

### Serial Status Values

Serial status is a Spatie state cast. Use the state classes for persisted values
and `SerialStatus::options()` for labelled select options:

```php
use AIArmada\Inventory\Features\Traceability\States\Available;
use AIArmada\Inventory\Features\Traceability\States\SerialStatus;

$serial->status = Available::getMorphClass();
$serial->save();

$value = $serial->status->getValue(); // 'available'
$label = $serial->status->label(); // 'Available'
$options = SerialStatus::options();
```

### Serial Lookup

```php
use AIArmada\Inventory\Features\Traceability\Queries\SerialLookupService;

$lookup = app(SerialLookupService::class);

// Find by serial number
$serial = $lookup->findBySerialNumber('SN-001-ABC');

// Search partial
$results = $lookup->searchBySerialNumber('SN-001', limit: 10);

// Get customer's warranty items
$warrantyItems = $lookup->getCustomerWarrantyItems($customerId);

// Get items with expiring warranty
$expiring = $lookup->getExpiringWarranty(daysAhead: 30);
```

## Inventory Costing

### FIFO Costing

```php
use AIArmada\Inventory\Features\Valuation\Persistence\FifoCostService;

$fifo = app(FifoCostService::class);

// Add cost layer on receipt
$fifo->addLayer($product, 100, unitCostMinor: 1500, locationId: $location->id);

// Get valuation
$valuation = $fifo->calculateValuation($product);
// ['quantity' => 100, 'value' => 150000, 'average_cost' => 1500, 'layers' => 1]

// Consume (on sale)
$result = $fifo->consume($product, 20);
// ['consumed' => 20, 'cost' => 30000, 'layers' => [...]]
```

### Weighted Average Costing

```php
use AIArmada\Inventory\Features\Valuation\Persistence\WeightedAverageCostService;

$wac = app(WeightedAverageCostService::class);

// Record purchase (automatically recalculates average)
$result = $wac->recordPurchase($product, 100, unitCostMinor: 1600);
// ['new_average_cost' => 1550, 'layer' => InventoryCostLayer]

// Get current average cost
$avgCost = $wac->getCurrentAverageCost($product);
```

### Standard Costing

```php
use AIArmada\Inventory\Features\Valuation\Persistence\StandardCostService;
use Carbon\CarbonImmutable;

$stdCost = app(StandardCostService::class);

// Set standard cost
$stdCost->setStandardCost(
    $product,
    standardCostMinor: 1500,
    effectiveFrom: CarbonImmutable::now(),
    approvedBy: auth()->id()
);

// Calculate variance
$variance = $stdCost->calculateVariance($product, actualCostMinor: 1600);
// ['variance' => 100, 'variance_percentage' => 6.67, 'favorable' => false]
```

### Valuation Snapshots

Cost layers, standard costs and snapshots use PostgreSQL `bigint` for minor-unit amounts and quantities. Existing installations must widen these columns in place before storing larger values. The updated table creation migrations apply to new installations. The maximum supported layer value remains the signed 64-bit integer limit.

```php
use AIArmada\Inventory\Features\Valuation\Persistence\ValuationService;

$valuationService = app(ValuationService::class);

// Create month-end snapshot
$snapshot = $valuationService->createSnapshot(CostingMethod::Fifo);

// Get historical snapshots for a range
$snapshots = $valuationService->getSnapshotsForRange(CostingMethod::Fifo, $from, $to);
```

## Demand Forecasting

```php
use AIArmada\Inventory\Features\Replenishment\Persistence\DemandForecastService;

$forecast = app(DemandForecastService::class);

// Record demand (call after each sale)
$forecast->recordDemand($product, quantity: 5, fulfilledQuantity: 5);

// Get average daily demand
$avgDemand = $forecast->calculateAverageDailyDemand($product, days: 30);

// Forecast next 7 days
$prediction = $forecast->forecastDemand($product, daysAhead: 7);
// ['forecast' => 35.5, 'confidence_low' => 28.2, 'confidence_high' => 42.8]

// Get trend
$trend = $forecast->calculateTrend($product); // positive = increasing, negative = decreasing
```

## Replenishment

```php
use AIArmada\Inventory\Features\Replenishment\Persistence\ReplenishmentService;

$replenishment = app(ReplenishmentService::class);

// Generate suggestions for items below reorder point
$suggestions = $replenishment->generateSuggestions();

// Get pending suggestions by urgency
$pending = $replenishment->getPendingSuggestions();

// Get critical (stockout imminent)
$critical = $replenishment->getCriticalSuggestions();

// Approve and process
$replenishment->approve($suggestion, approvedBy: auth()->id());
```

## Order Inventory Operations (Idempotency)

When the Inventory package processes inventory commands from the Orders package, each logical operation is recorded in an `InventoryOperation` record. This guarantees that even if an event is delivered more than once (queue retries, replays, concurrent callbacks), the inventory is mutated exactly once.

### Operation Identity

Each operation is uniquely identified by `(order_id, kind)` where kind is either `deduction` or `release`. The database enforces this uniqueness, serializing concurrent attempts at the row level.

### Operation States

| State | Meaning |
|-------|---------|
| `pending` | Operation created, processing not yet started or in progress |
| `completed` | Operation finished successfully — deduplicated on retry |
| `failed` | Operation failed — may be retried |

### Retry Behavior

- If an operation is already `completed`, subsequent delivery of the same inventory command is a no-op. No new movements or stock mutations occur.
- If an operation is `pending`, the listener locks the row and proceeds. A concurrent duplicate is serialized by the unique database constraint.
- Completion is recorded within the same database transaction as the stock mutations.

### Cross-package Integration

The canonical event path for order-driven inventory operations is:

```
Order transition commits (after local DB transaction)
  → Order domain event (OrderProcessingStarted / OrderCancelInitiated)
  → Orders listener translates to inventory event
  → Inventory listener processes once, guarded by InventoryOperation
```

Inventory commands are never dispatched synchronously from within an Order transition body. One transition produces one logical inventory operation.

## Events

The package dispatches events you can listen to:

| Event | When Dispatched |
|-------|-----------------|
| `InventoryReceived` | Stock received at location |
| `InventoryShipped` | Stock shipped from location |
| `InventoryTransferred` | Stock moved between locations |
| `InventoryAdjusted` | Stock count adjusted |
| `InventoryAllocated` | Stock reserved for cart/order |
| `Features/Reservations/Events/InventoryReleased` | Reserved stock released |
| `LowInventoryDetected` | Stock falls below reorder point |
| `OutOfInventory` | Stock reaches zero |
| `SafetyStockBreached` | Stock falls below safety stock |
| `StockRestored` | Stock recovers from critical level |
| `MaxStockExceeded` | Stock exceeds max threshold |
| `BatchCreated` | New batch created |
| `BatchExpired` | Batch reached expiry date |
| `BatchRecalled` | Batch marked for recall |

### Listening to Events

```php
// In EventServiceProvider
protected $listen = [
    \AIArmada\Inventory\Features\Stock\Events\LowInventoryDetected::class => [
        \App\Listeners\SendLowStockAlert::class,
    ],
];
```

## Console Commands

```bash
# Clean up expired allocations
php artisan inventory:cleanup-allocations
php artisan inventory:cleanup-allocations --dry-run

# Create valuation snapshot
php artisan inventory:create-valuation-snapshot
php artisan inventory:create-valuation-snapshot --method=weighted_average
php artisan inventory:create-valuation-snapshot --location=uuid-here
php artisan inventory:create-valuation-snapshot --date=2026-01-31
```

| Command | Option | Default | Purpose |
|---------|--------|---------|---------|
| `inventory:cleanup-allocations` | `--dry-run` | off | Report what would be cleaned without changing anything |
| `inventory:create-valuation-snapshot` | `--method=` | `fifo` | Costing method (`fifo`, `weighted_average`, `standard`, `lifo`, `specific_identification`) |
| `inventory:create-valuation-snapshot` | `--location=` | all locations | Limit the snapshot to one location UUID |
| `inventory:create-valuation-snapshot` | `--date=` | today | Snapshot date |

## Using Traits on Your Models

### HasInventory Trait

```php
use AIArmada\Inventory\Features\Stock\Traits\HasInventory;

class Product extends Model
{
    use HasInventory;
}

// Now you can read:
$product->inventoryLevels;
$product->inventoryMovements;
$product->getTotalAvailable();
$product->hasInventory(10);
```

`HasInventory` is intentionally read-oriented. Use `InventoryService` for stock
mutations and `InventoryAllocationService` or the checkout reservation contract
for cart and checkout reservations; those services enforce location and owner
validation at the write boundary.

Inventory coordinates are stored as nullable `decimal(10,2)` values and exposed
with matching `decimal:2` casts. Distance calculations convert those values to
floats at the calculation boundary. Locations missing either horizontal
coordinate remain valid and sort after coordinate-aware locations.

### HasSerialNumbers Trait

```php
use AIArmada\Inventory\Features\Traceability\Traits\HasSerialNumbers;

class Product extends Model
{
    use HasInventory, HasSerialNumbers;
}

// Now you can:
$product->serials;
$product->availableSerials();
$product->findSerial('SN-001');
```
