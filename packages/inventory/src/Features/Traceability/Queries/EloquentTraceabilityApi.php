<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Traceability\Queries;

use AIArmada\Inventory\Data\InventoryBatchData;
use AIArmada\Inventory\Data\InventorySerialData;
use AIArmada\Inventory\Features\Traceability\Actions\DeleteTraceabilityRecord;
use AIArmada\Inventory\Features\Traceability\Actions\RegisterTraceability;
use AIArmada\Inventory\Features\Traceability\Actions\UpdateTraceabilityDetails;
use AIArmada\Inventory\Features\Traceability\Api\TraceabilityApi;
use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerial;
use AIArmada\Inventory\Features\Traceability\States\Available;
use AIArmada\Inventory\Features\Traceability\States\SerialStatus;
use Illuminate\Database\Eloquent\Model;

final readonly class EloquentTraceabilityApi implements TraceabilityApi
{
    public function __construct(
        private RegisterTraceability $register,
        private UpdateTraceabilityDetails $update,
        private DeleteTraceabilityRecord $delete,
    ) {}

    /** @return class-string<Model> */
    public function inventoryBatchModelClass(): string
    {
        return InventoryBatch::class;
    }

    public function inventorySerialModelClass(): string
    {
        return InventorySerial::class;
    }

    public function registerBatch(string $levelId, array $attributes): InventoryBatchData
    {
        return $this->batchData($this->register->batch($levelId, $attributes));
    }

    public function registerSerial(string $levelId, array $attributes): InventorySerialData
    {
        return $this->serialData($this->register->serial($levelId, $attributes));
    }

    public function updateBatch(string $batchId, array $attributes): InventoryBatchData
    {
        return $this->batchData($this->update->batch($this->batch($batchId), $attributes));
    }

    public function updateSerial(string $serialId, array $attributes): InventorySerialData
    {
        return $this->serialData($this->update->serial($this->serial($serialId), $attributes));
    }

    public function deleteTraceabilityRecord(string $recordId): bool
    {
        $record = InventoryBatch::query()->withoutGlobalScopes()->find($recordId)
            ?? InventorySerial::query()->withoutGlobalScopes()->find($recordId);

        if ($record === null) {
            return false;
        }

        return $this->delete->execute($record);
    }

    public function serialStatusOptions(): array
    {
        return SerialStatus::options();
    }

    public function availableSerialStatus(): string
    {
        return Available::getMorphClass();
    }

    private function batch(string $batchId): InventoryBatch
    {
        return InventoryBatch::query()->findOrFail($batchId);
    }

    private function serial(string $serialId): InventorySerial
    {
        return InventorySerial::query()->findOrFail($serialId);
    }

    private function batchData(InventoryBatch $batch): InventoryBatchData
    {
        return new InventoryBatchData(
            id: (string) $batch->getKey(),
            batchNumber: (string) $batch->batch_number,
            status: (string) $batch->status,
        );
    }

    private function serialData(InventorySerial $serial): InventorySerialData
    {
        return new InventorySerialData(
            id: (string) $serial->getKey(),
            serialNumber: (string) $serial->serial_number,
            status: $serial->getStatusEnum()->getValue(),
        );
    }
}
