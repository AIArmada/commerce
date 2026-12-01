<?php

declare(strict_types=1);

use AIArmada\Inventory\Enums\ReorderUrgency;

test('ReorderUrgency fromDaysUntilStockout calculates correctly', function (): void {
    expect(ReorderUrgency::fromDaysUntilStockout(null))->toBe(ReorderUrgency::Low);
    expect(ReorderUrgency::fromDaysUntilStockout(10, 5))->toBe(ReorderUrgency::Normal);
    expect(ReorderUrgency::fromDaysUntilStockout(5, 5))->toBe(ReorderUrgency::Critical);
    expect(ReorderUrgency::fromDaysUntilStockout(3, 5))->toBe(ReorderUrgency::Critical);
    expect(ReorderUrgency::fromDaysUntilStockout(0, 5))->toBe(ReorderUrgency::Critical);
    expect(ReorderUrgency::fromDaysUntilStockout(-1, 5))->toBe(ReorderUrgency::Critical);
});
