<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Traceability\Traits;

use AIArmada\Inventory\Enums\SerialCondition;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerial;
use AIArmada\Inventory\Features\Traceability\Persistence\SerialService;
use AIArmada\Inventory\Features\Traceability\States\Available;
use AIArmada\Inventory\Features\Traceability\States\SerialStatus;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\DB;

/**
 * @property-read Collection<int, InventorySerial> $serials
 */
trait HasSerialNumbers
{
    /**
     * @return MorphMany<InventorySerial, $this>
     */
    public function serials(): MorphMany
    {
        $relation = $this->morphMany(InventorySerial::class, 'inventoryable');

        InventoryOwnerScope::applyToLocationQuery($relation->getQuery());

        return $relation;
    }

    /**
     * @return Collection<int, InventorySerial>
     */
    public function availableSerials(): Collection
    {
        return $this->serials()
            ->where('status', SerialStatus::normalize(Available::class))
            ->get();
    }

    /**
     * Get sellable serials (available or refurbished in new condition).
     *
     * @return Collection<int, InventorySerial>
     */
    public function sellableSerials(): Collection
    {
        return $this->serials()
            ->sellable()
            ->get();
    }

    /**
     * @return Collection<int, InventorySerial>
     */
    public function serialsAtLocation(string $locationId): Collection
    {
        return $this->serials()
            ->atLocation($locationId)
            ->get();
    }

    /**
     * @return Collection<int, InventorySerial>
     */
    public function serialsByStatus(SerialStatus | string $status): Collection
    {
        return $this->serials()
            ->where('status', SerialStatus::normalize($status))
            ->get();
    }

    /**
     * @return Collection<int, InventorySerial>
     */
    public function serialsByCondition(SerialCondition $condition): Collection
    {
        return $this->serials()
            ->where('condition', $condition->value)
            ->get();
    }

    public function registerSerial(
        string $serialNumber,
        ?string $locationId = null,
        ?string $batchId = null,
        SerialCondition $condition = SerialCondition::New,
        ?int $unitCostMinor = null,
        ?CarbonImmutable $warrantyExpiresAt = null
    ): InventorySerial {
        return app(SerialService::class)->register(
            $this,
            $serialNumber,
            $locationId,
            $batchId,
            $condition,
            $unitCostMinor,
            $warrantyExpiresAt,
        );
    }

    /**
     * @param  array<int, string>  $serialNumbers
     * @return Collection<int, InventorySerial>
     */
    public function registerSerials(
        array $serialNumbers,
        ?string $locationId = null,
        ?string $batchId = null,
        SerialCondition $condition = SerialCondition::New,
        ?int $unitCostMinor = null,
        ?CarbonImmutable $warrantyExpiresAt = null
    ): Collection {
        return app(SerialService::class)->registerMany(
            $this,
            array_values($serialNumbers),
            $locationId,
            $batchId,
            $condition,
            $unitCostMinor,
            $warrantyExpiresAt,
        );
    }

    /**
     * @return array<string, int>
     */
    public function serialCountsByStatus(): array
    {
        $counts = $this->serials()
            ->selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status')
            ->toArray();

        $result = [];
        foreach (SerialStatus::classes() as $statusClass) {
            $value = $statusClass::getMorphClass();
            $result[$value] = $counts[$value] ?? 0;
        }

        return $result;
    }

    /**
     * @return array<string, int>
     */
    public function serialCountsByCondition(): array
    {
        $counts = $this->serials()
            ->select('condition', DB::raw('count(*) as count'))
            ->groupBy('condition')
            ->pluck('count', 'condition')
            ->toArray();

        $result = [];
        foreach (SerialCondition::cases() as $condition) {
            $result[$condition->value] = $counts[$condition->value] ?? 0;
        }

        return $result;
    }

    public function totalSerialCount(): int
    {
        return $this->serials()->count();
    }

    public function availableSerialCount(): int
    {
        return $this->serials()
            ->where('status', SerialStatus::normalize(Available::class))
            ->count();
    }

    public function sellableSerialCount(): int
    {
        return $this->serials()
            ->sellable()
            ->count();
    }

    public function hasAvailableSerial(): bool
    {
        return $this->serials()
            ->where('status', SerialStatus::normalize(Available::class))
            ->exists();
    }

    /**
     * Get the next available serial (FIFO).
     */
    public function getNextAvailableSerial(?string $locationId = null): ?InventorySerial
    {
        $query = $this->serials()
            ->where('status', SerialStatus::normalize(Available::class))
            ->orderBy('received_at');

        if ($locationId !== null) {
            $query->where('location_id', $locationId);
        }

        return $query->first();
    }

    public function findSerial(string $serialNumber): ?InventorySerial
    {
        return $this->serials()
            ->where('serial_number', $serialNumber)
            ->first();
    }

    public function hasSerial(string $serialNumber): bool
    {
        return $this->serials()
            ->where('serial_number', $serialNumber)
            ->exists();
    }

    public function totalSerialValue(): int
    {
        return (int) $this->serials()->sum('unit_cost_minor');
    }

    public function availableSerialValue(): int
    {
        return (int) $this->serials()
            ->where('status', SerialStatus::normalize(Available::class))
            ->sum('unit_cost_minor');
    }

    /**
     * @return Collection<int, InventorySerial>
     */
    public function serialsWithExpiringWarranty(int $daysAhead = 30): Collection
    {
        return $this->serials()
            ->whereNotNull('warranty_expires_at')
            ->where('warranty_expires_at', '>', CarbonImmutable::now())
            ->where('warranty_expires_at', '<=', CarbonImmutable::now()->addDays($daysAhead))
            ->orderBy('warranty_expires_at')
            ->get();
    }

    /**
     * @return Collection<int, InventorySerial>
     */
    public function serialsUnderWarranty(): Collection
    {
        return $this->serials()
            ->whereNotNull('warranty_expires_at')
            ->where('warranty_expires_at', '>', CarbonImmutable::now())
            ->get();
    }
}
