<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Api;

use AIArmada\Inventory\Data\InventoryLevelData;
use AIArmada\Inventory\Data\InventoryLocationData;
use AIArmada\Inventory\Data\InventoryMovementData;

interface StockApi
{
    /** @return class-string */
    public function inventoryLocationModelClass(): string;

    /** @return class-string */
    public function inventoryLevelModelClass(): string;

    /** @return class-string */
    public function inventoryMovementModelClass(): string;

    /** @return list<string> */
    public function stockEventClasses(): array;

    /** @param array<string, mixed> $attributes */
    public function createLocation(array $attributes): InventoryLocationData;

    /** @param array<string, mixed> $attributes */
    public function updateLocation(string $locationId, array $attributes): InventoryLocationData;

    public function deleteLocation(string $locationId): bool;

    public function locationExistsForMutation(string $locationId): bool;

    /** @param list<string> $locationIds */
    public function countWritableLocations(array $locationIds): int;

    public function locationNameForMutation(?string $locationId): ?string;

    /**
     * @return array<string, string>
     */
    public function searchLocations(string $search, ?string $excludeLocationId = null): array;

    /** @param array<string, mixed> $attributes */
    public function updateLevel(string $levelId, array $attributes): InventoryLevelData;

    public function deleteLevel(string $levelId): bool;

    public function onHandQuantity(string $inventoryableType, string $inventoryableId, string $locationId): int;

    public function totalAvailable(string $inventoryableType, string $inventoryableId): int;

    /** @return array<string, string> */
    public function searchLevels(string $search): array;

    public function levelLabelForMutation(string $levelId): ?string;

    public function ownerScopingEnabled(): bool;

    public function inventoryComponentIdentityAvailable(string $inventoryableType, string $inventoryableId): bool;

    public function activeLocationForOwner(string $locationId, ?string $ownerType, string | int | null $ownerId): ?InventoryLocationData;

    public function canFulfillOrderAtLocation(string $orderId, string $locationId): bool;

    public function bestFulfillmentLocationForOrder(string $orderId): ?InventoryLocationData;

    public function receiveStock(string $inventoryableType, string $inventoryableId, string $locationId, int $quantity, ?string $reason, ?string $note, ?string $userId, ?string $occurredAt): InventoryMovementData;

    public function receiveStockAtDefault(string $inventoryableType, string $inventoryableId, int $quantity, ?string $reason, ?string $note, ?string $userId): InventoryMovementData;

    public function shipStock(string $inventoryableType, string $inventoryableId, string $locationId, int $quantity, ?string $reason, ?string $note, ?string $userId, ?string $occurredAt): InventoryMovementData;

    public function transferStock(string $inventoryableType, string $inventoryableId, string $fromLocationId, string $toLocationId, int $quantity, ?string $note, ?string $userId): InventoryMovementData;

    public function adjustStock(string $inventoryableType, string $inventoryableId, string $locationId, int $newQuantity, ?string $reason, ?string $note, ?string $userId): InventoryMovementData;

    public function bootstrapStockAtDefault(string $inventoryableType, string $inventoryableId, int $minimumOnHand, ?string $reason, ?string $note): void;

    /** @return array{total_locations: int, active_locations: int, total_skus: int, total_on_hand: int, total_reserved: int, active_allocations: int} */
    public function overview(): array;

    /** @return array{receipts: int, shipments: int, transfers: int, adjustments: int, total: int} */
    public function movementStats(int $days = 30): array;

    public function lowInventoryCount(?int $threshold = null): int;

    public function outOfStockCount(): int;

    public function lowStockCount(): int;

    /** @return list<array<string, mixed>> */
    public function abcAnalysis(): array;

    /** @return list<array<string, mixed>> */
    public function dailyMovementTrends(): array;

    public function syncDefaultInventoryQuantity(string $inventoryableType, string $inventoryableId, int $quantity): void;

    public function shipFromDefaultInventory(string $inventoryableType, string $inventoryableId, int $quantity, string $reason, ?string $reference = null): void;

    public function restoredInventoryQuantity(string $inventoryableType, string $inventoryableId, string $reason): int;

    /** @return array<string, int> */
    public function restoredInventoryQuantitiesByLocation(string $inventoryableType, string $inventoryableId, string $reason): array;

    /**
     * @param  list<string>  $references
     * @return list<InventoryShipmentData>
     */
    public function inventoryShipmentsForReferences(string $inventoryableType, string $inventoryableId, array $references): array;
}
