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
    it('finds serial by exact serial number', function (): void {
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
    });

    it('returns null when serial not found', function (): void {
        $found = $this->service->findBySerialNumber('NONEXISTENT');

        expect($found)->toBeNull();
    });

    it('finds serial by serial number or fails', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'serial_number' => 'SN-12345',
        ]);

        $serial = $this->service->findBySerialNumberOrFail('SN-12345');

        expect($serial->serial_number)->toBe('SN-12345');
    });

    it('throws exception when serial not found', function (): void {
        $this->service->findBySerialNumberOrFail('NONEXISTENT');
    })->throws(ModelNotFoundException::class);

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

    it('gets serials for model', function (): void {
        InventorySerial::factory()->count(2)->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
        ]);

        $serials = $this->service->getForModel($this->item);

        expect($serials)->toHaveCount(2);
    });

    it('gets serials at location', function (): void {
        InventorySerial::factory()->count(3)->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
        ]);

        $serials = $this->service->getAtLocation($this->location->id);

        expect($serials)->toHaveCount(3);
    });

    it('gets serials by batch', function (): void {
        InventorySerial::factory()->count(2)->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
        ]);

        $serials = $this->service->getByBatch($this->batch->id);

        expect($serials)->toHaveCount(2);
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

    it('gets available serials for sale', function (): void {
        InventorySerial::factory()->create([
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

        $available = $this->service->getAvailableForSale($this->item);

        expect($available)->toHaveCount(1);
    });

    it('gets available serials filtered by location', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'status' => SerialStatus::normalize(Available::class),
            'condition' => SerialCondition::New,
        ]);

        $location2 = InventoryLocation::factory()->create();
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $location2->id,
            'batch_id' => $this->batch->id,
            'status' => SerialStatus::normalize(Available::class),
            'condition' => SerialCondition::New,
        ]);

        $available = $this->service->getAvailableForSale($this->item, $this->location->id);

        expect($available)->toHaveCount(1);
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

    it('checks if serial number exists', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'serial_number' => 'EXISTING-001',
        ]);

        expect($this->service->serialNumberExists('EXISTING-001'))->toBeTrue();
        expect($this->service->serialNumberExists('NONEXISTENT'))->toBeFalse();
    });

    it('validates serial numbers availability', function (): void {
        InventorySerial::factory()->create([
            'inventoryable_type' => $this->item->getMorphClass(),
            'inventoryable_id' => $this->item->getKey(),
            'location_id' => $this->location->id,
            'batch_id' => $this->batch->id,
            'serial_number' => 'USED-001',
        ]);

        $result = $this->service->validateSerialNumbers(['USED-001', 'FRESH-001', 'FRESH-002']);

        expect($result['USED-001'])->toBeFalse();
        expect($result['FRESH-001'])->toBeTrue();
        expect($result['FRESH-002'])->toBeTrue();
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
