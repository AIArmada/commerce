<?php

declare(strict_types=1);

use AIArmada\Inventory\Features\Traceability\Models\InventorySerial;
use AIArmada\Inventory\Features\Traceability\States\Available;
use AIArmada\Inventory\Features\Traceability\States\Disposed;
use AIArmada\Inventory\Features\Traceability\States\Lost;
use AIArmada\Inventory\Features\Traceability\States\Reserved;
use AIArmada\Inventory\Features\Traceability\States\Returned;
use AIArmada\Inventory\Features\Traceability\States\SerialStatus;
use AIArmada\Inventory\Features\Traceability\States\Shipped;
use AIArmada\Inventory\Features\Traceability\States\Sold;

test('every serial status round-trips through the state cast', function (): void {
    $expectedValues = [
        'available',
        'reserved',
        'sold',
        'shipped',
        'returned',
        'in_repair',
        'disposed',
        'lost',
        'recalled',
    ];

    $stateClasses = SerialStatus::classes();
    $morphValues = array_map(
        static fn (string $stateClass): string => $stateClass::getMorphClass(),
        $stateClasses,
    );

    expect($morphValues)->toEqualCanonicalizing($expectedValues);

    foreach ($stateClasses as $stateClass) {
        $serial = InventorySerial::factory()->create([
            'status' => $stateClass::getMorphClass(),
        ]);
        $reloaded = $serial->fresh();

        expect($reloaded)->toBeInstanceOf(InventorySerial::class);

        if (! $reloaded instanceof InventorySerial) {
            continue;
        }

        expect($reloaded->status)->toBeInstanceOf($stateClass);
        expect($reloaded->status->getValue())->toBe($stateClass::getMorphClass());
    }
});

test('SerialStatus canTransitionTo works correctly', function (): void {
    $available = new InventorySerial(['status' => Available::class]);
    $sold = new InventorySerial(['status' => Sold::class]);
    $disposed = new InventorySerial(['status' => Disposed::class]);
    $lost = new InventorySerial(['status' => Lost::class]);

    expect($available->status->canTransitionTo(Reserved::class))->toBeTrue();
    expect($available->status->canTransitionTo(Disposed::class))->toBeTrue();
    expect($sold->status->canTransitionTo(Available::class))->toBeFalse();
    expect($disposed->status->canTransitionTo(Available::class))->toBeFalse();
    expect($sold->status->canTransitionTo(Shipped::class))->toBeTrue();
    expect($sold->status->canTransitionTo(Returned::class))->toBeTrue();
    expect($lost->status->canTransitionTo(Available::class))->toBeTrue();
});
