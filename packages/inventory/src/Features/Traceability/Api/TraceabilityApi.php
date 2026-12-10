<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Traceability\Api;

use AIArmada\Inventory\Data\InventoryBatchData;
use AIArmada\Inventory\Data\InventorySerialData;

interface TraceabilityApi
{
    /** @return class-string */
    public function inventoryBatchModelClass(): string;

    public function inventorySerialModelClass(): string;

    /** @param array<string, mixed> $attributes */
    public function registerBatch(string $levelId, array $attributes): InventoryBatchData;

    /** @param array<string, mixed> $attributes */
    public function registerSerial(string $levelId, array $attributes): InventorySerialData;

    /** @param array<string, mixed> $attributes */
    public function updateBatch(string $batchId, array $attributes): InventoryBatchData;

    /** @param array<string, mixed> $attributes */
    public function updateSerial(string $serialId, array $attributes): InventorySerialData;

    public function deleteTraceabilityRecord(string $recordId): bool;

    /** @return array<string, string> */
    public function serialStatusOptions(): array;

    public function availableSerialStatus(): string;
}
