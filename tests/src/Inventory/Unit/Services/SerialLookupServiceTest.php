<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\Inventory\Enums\SerialCondition;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerial;
use AIArmada\Inventory\Features\Traceability\Queries\SerialLookupService;
use AIArmada\Inventory\Features\Traceability\States\Available;
use AIArmada\Inventory\Features\Traceability\States\Reserved;
use AIArmada\Inventory\Features\Traceability\States\SerialStatus;
use AIArmada\Inventory\Features\Traceability\States\Sold;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;

beforeEach(function (): void {
    $this->item = InventoryItem::create(['name' => 'Test Product']);
    $this->location = InventoryLocation::factory()->create();
    $this->batch = InventoryBatch::factory()->forInventoryable(
        InventoryItem::class,
        $this->item->id,
    )->create([
        'location_id' => $this->location->id,
    ]);
    $this->service = new SerialLookupService;
});

describe('SerialLookupService', function (): void {
    it('finds and validates existing serial numbers and rejects missing numbers', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'serial_number' => 'SN-12345',
        ]);

        $found = $this->service->findBySerialNumber('SN-12345');

        expect($found)->not->toBeNull();
        expect($found->id)->toBe($serial->id);
        expect($found->serial_number)->toBe('SN-12345');
        expect($this->service->findBySerialNumberOrFail('SN-12345')->id)->toBe($serial->id);
        expect($this->service->findBySerialNumber('NONEXISTENT'))->toBeNull();
        expect(fn () => $this->service->findBySerialNumberOrFail('NONEXISTENT'))->toThrow(ModelNotFoundException::class);
        expect($this->service->serialNumberExists('SN-12345'))->toBeTrue();
        expect($this->service->serialNumberExists('NONEXISTENT'))->toBeFalse();
        expect($this->service->validateSerialNumbers(['SN-12345', 'FRESH-001', 'FRESH-002']))->toBe([
            'SN-12345' => false,
            'FRESH-001' => true,
            'FRESH-002' => true,
        ]);
    });

    it('searches serials by partial serial number', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'serial_number' => 'ABC-12345',
        ]);

        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'serial_number' => 'XYZ-12345',
        ]);

        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'serial_number' => 'ABC-99999',
        ]);

        $results = $this->service->searchBySerialNumber('12345');

        expect($results)->toHaveCount(2);
    });

    it('finds serial by order id', function (): void {
        $serial = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'order_id' => '018f0000-0000-7000-8000-000000000100',
        ]);

        $found = $this->service->findByOrderId('018f0000-0000-7000-8000-000000000100');

        expect($found)->not->toBeNull();
        expect($found->id)->toBe($serial->id);
    });

    it('gets all serials by order id', function (): void {
        InventorySerial::factory()->count(3)->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'order_id' => '018f0000-0000-7000-8000-000000000101',
        ]);

        $serials = $this->service->getAllByOrderId('018f0000-0000-7000-8000-000000000101');

        expect($serials)->toHaveCount(3);
    });

    it('gets serials by customer id', function (): void {
        InventorySerial::factory()->count(2)->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'customer_id' => '018f0000-0000-7000-8000-000000000102',
            'sold_at' => CarbonImmutable::now(),
        ]);

        $serials = $this->service->getByCustomerId('018f0000-0000-7000-8000-000000000102');

        expect($serials)->toHaveCount(2);
    });

    it('gets the persisted serials for their model, batch and location', function (): void {
        $serials = InventorySerial::factory()->count(3)->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
        ]);

        $ids = $serials->pluck('id')->sort()->values()->all();

        expect($this->service->getForModel($this->item)->pluck('id')->sort()->values()->all())->toBe($ids);
        expect($this->service->getByBatch($this->batch->id)->pluck('id')->sort()->values()->all())->toBe($ids);
        expect($this->service->getAtLocation($this->location->id)->pluck('id')->sort()->values()->all())->toBe($ids);
    });

    it('gets serials by status', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'status' => SerialStatus::normalize(Available::class),
        ]);

        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'status' => SerialStatus::normalize(Sold::class),
        ]);

        $available = $this->service->getByStatus(Available::class);

        expect($available)->toHaveCount(1);
    });

    it('gets serials by condition', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'condition' => SerialCondition::New,
        ]);

        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'condition' => SerialCondition::Damaged,
        ]);

        $newCondition = $this->service->getByCondition(SerialCondition::New);

        expect($newCondition)->toHaveCount(1);
    });

    it('gets only sellable serials and optionally filters them by location', function (): void {
        $local = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'status' => SerialStatus::normalize(Available::class),
            'condition' => SerialCondition::New,
        ]);

        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'status' => SerialStatus::normalize(Sold::class),
        ]);

        $location2 = InventoryLocation::factory()->create();
        $remote = InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $location2->id,
            'batch_id' => null,
            'status' => SerialStatus::normalize(Available::class),
            'condition' => SerialCondition::New,
        ]);

        expect($this->service->getAvailableForSale($this->item)->pluck('id')->sort()->values()->all())
            ->toBe(collect([$local->id, $remote->id])->sort()->values()->all());
        expect($this->service->getAvailableForSale($this->item, $this->location->id)->pluck('id')->all())
            ->toBe([$local->id]);
    });

    it('gets serials with expiring warranty', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'warranty_expires_at' => CarbonImmutable::now()->addDays(15),
        ]);

        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'warranty_expires_at' => CarbonImmutable::now()->addDays(60),
        ]);

        $expiring = $this->service->getExpiringWarranty(30);

        expect($expiring)->toHaveCount(1);
    });

    it('gets customer warranty items', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'customer_id' => '018f0000-0000-7000-8000-000000000103',
            'status' => SerialStatus::normalize(Sold::class),
            'warranty_expires_at' => CarbonImmutable::now()->addYear(),
        ]);

        $items = $this->service->getCustomerWarrantyItems('018f0000-0000-7000-8000-000000000103');

        expect($items)->toHaveCount(1);
    });

    it('searches with multiple criteria', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'serial_number' => 'TEST-001',
            'status' => SerialStatus::normalize(Available::class),
            'condition' => SerialCondition::New,
        ]);

        $results = $this->service->search([
            'serial_number' => 'TEST',
            'status' => SerialStatus::normalize(Available::class),
        ]);

        expect($results->total())->toBe(1);
    });

    it('matches wildcard characters literally in criteria searches', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'serial_number' => 'LITERAL-100%PCT',
        ]);

        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'serial_number' => 'LITERAL-100XPCT',
        ]);

        $results = $this->service->search(['serial_number' => '100%']);

        expect($results->total())->toBe(1);
        expect($results->first()->serial_number)->toBe('LITERAL-100%PCT');
    });

    it('matches wildcard characters literally in partial searches', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'serial_number' => 'WILD_UNDERSCORE',
        ]);

        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'serial_number' => 'WILDXUNDERSCORE',
        ]);

        $results = $this->service->searchBySerialNumber('WILD_');

        expect($results)->toHaveCount(1);
        expect($results->first()->serial_number)->toBe('WILD_UNDERSCORE');
    });

    it('counts serials by status for model', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'status' => SerialStatus::normalize(Available::class),
        ]);

        InventorySerial::factory()->count(2)->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'status' => SerialStatus::normalize(Sold::class),
        ]);

        $counts = $this->service->countByStatus($this->item);

        expect($counts[SerialStatus::normalize(Available::class)])->toBe(1);
        expect($counts[SerialStatus::normalize(Sold::class)])->toBe(2);
    });

    it('counts serials by condition for model', function (): void {
        InventorySerial::factory()->count(2)->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'condition' => SerialCondition::New,
        ]);

        $counts = $this->service->countByCondition($this->item);

        expect($counts[SerialCondition::New->value])->toBe(2);
    });

    it('gets total value at location', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'unit_cost_minor' => 1000,
        ]);

        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'unit_cost_minor' => 500,
        ]);

        $total = $this->service->getTotalValue($this->location->id);

        expect($total)->toBe(1500);
    });

    it('gets total value for model', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'unit_cost_minor' => 2000,
            'status' => SerialStatus::normalize(Available::class),
        ]);

        $total = $this->service->getTotalValueForModel($this->item, SerialStatus::normalize(Available::class));

        expect($total)->toBe(2000);
    });

    it('searches with array of statuses', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'status' => SerialStatus::normalize(Available::class),
        ]);

        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'status' => SerialStatus::normalize(Reserved::class),
        ]);

        $results = $this->service->search([
            'status' => [Available::class, Reserved::class],
        ]);

        expect($results->total())->toBe(2);
    });

    it('searches with date ranges', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'received_at' => CarbonImmutable::now()->subDays(5),
        ]);

        $results = $this->service->search([
            'received_from' => CarbonImmutable::now()->subWeek(),
            'received_to' => CarbonImmutable::now(),
        ]);

        expect($results->total())->toBe(1);
    });

    it('searches with cost range', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'unit_cost_minor' => 1500,
        ]);

        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'unit_cost_minor' => 500,
        ]);

        $results = $this->service->search([
            'min_cost' => 1000,
        ]);

        expect($results->total())->toBe(1);
    });

    it('searches with warranty filters', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'warranty_expires_at' => CarbonImmutable::now()->addYear(),
        ]);

        $results = $this->service->search([
            'has_warranty' => true,
            'under_warranty' => true,
        ]);

        expect($results->total())->toBe(1);
    });
});
