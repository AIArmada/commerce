<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Queries;

use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Inventory\Data\InventoryLevelData;
use AIArmada\Inventory\Data\InventoryLocationData;
use AIArmada\Inventory\Data\InventoryMovementData;
use AIArmada\Inventory\Enums\MovementType;
use AIArmada\Inventory\Features\Stock\Actions\DeleteInventoryLevel;
use AIArmada\Inventory\Features\Stock\Actions\SaveInventoryLocation;
use AIArmada\Inventory\Features\Stock\Actions\SetDefaultInventoryQuantity;
use AIArmada\Inventory\Features\Stock\Actions\UpdateInventoryLevel;
use AIArmada\Inventory\Features\Stock\Api\InventoryShipmentData;
use AIArmada\Inventory\Features\Stock\Api\StockApi;
use AIArmada\Inventory\Features\Stock\Events\InventoryAdjusted;
use AIArmada\Inventory\Features\Stock\Events\InventoryReceived;
use AIArmada\Inventory\Features\Stock\Events\InventoryShipped;
use AIArmada\Inventory\Features\Stock\Events\InventoryTransferred;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Stock\Models\InventoryMovement;
use AIArmada\Inventory\Features\Stock\Services\InventoryService;
use AIArmada\Inventory\Queries\CompositeComponents;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use AIArmada\Orders\Models\Order;
use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

final readonly class EloquentStockApi implements StockApi
{
    public function __construct(
        private InventoryService $inventory,
        private SaveInventoryLocation $locations,
        private UpdateInventoryLevel $updateLevelAction,
        private DeleteInventoryLevel $deleteLevelAction,
        private StockLevelReport $stockLevelReport,
        private MovementAnalysisReport $movementAnalysisReport,
        private InventoryStockQuery $stockQuery,
        private SetDefaultInventoryQuantity $setDefaultInventoryQuantity,
        private FulfillmentLocationService $fulfillmentLocations,
    ) {}

    /** @return class-string<Model> */
    public function inventoryLocationModelClass(): string
    {
        return InventoryLocation::class;
    }

    /** @return class-string<Model> */
    public function inventoryLevelModelClass(): string
    {
        return InventoryLevel::class;
    }

    /** @return class-string<Model> */
    public function inventoryMovementModelClass(): string
    {
        return InventoryMovement::class;
    }

    public function stockEventClasses(): array
    {
        return [
            InventoryAdjusted::class,
            InventoryReceived::class,
            InventoryShipped::class,
            InventoryTransferred::class,
        ];
    }

    public function createLocation(array $attributes): InventoryLocationData
    {
        return $this->locationData($this->locations->create($attributes));
    }

    public function updateLocation(string $locationId, array $attributes): InventoryLocationData
    {
        return $this->locationData($this->locations->update($this->location($locationId), $attributes));
    }

    public function deleteLocation(string $locationId): bool
    {
        return $this->locations->delete($this->location($locationId));
    }

    public function locationExistsForMutation(string $locationId): bool
    {
        return InventoryOwnerScope::forMutation(InventoryLocation::query())
            ->whereKey($locationId)
            ->exists();
    }

    public function countWritableLocations(array $locationIds): int
    {
        return InventoryOwnerScope::forMutation(InventoryLocation::query())
            ->whereKey($locationIds)
            ->count();
    }

    public function locationNameForMutation(?string $locationId): ?string
    {
        if ($locationId === null) {
            return null;
        }

        /** @var string|null $name */
        $name = InventoryOwnerScope::forMutation(InventoryLocation::query())
            ->whereKey($locationId)
            ->value('name');

        return $name;
    }

    public function searchLocations(string $search, ?string $excludeLocationId = null): array
    {
        $query = InventoryOwnerScope::forMutation(InventoryLocation::query())
            ->when($excludeLocationId !== null, fn (Builder $query): Builder => $query->whereNot('id', $excludeLocationId));
        LikeSearch::whereLike($query, 'name', LikeSearch::contains($search));

        /** @var array<string, string> $options */
        $options = $query
            ->orderBy('name')
            ->limit(50)
            ->pluck('name', 'id')
            ->all();

        return $options;
    }

    public function updateLevel(string $levelId, array $attributes): InventoryLevelData
    {
        return $this->levelData($this->updateLevelAction->execute($this->level($levelId), $attributes));
    }

    public function deleteLevel(string $levelId): bool
    {
        return $this->deleteLevelAction->execute($this->level($levelId));
    }

    public function onHandQuantity(string $inventoryableType, string $inventoryableId, string $locationId): int
    {
        $level = InventoryOwnerScope::forMutation(InventoryLevel::query())
            ->where('inventoryable_type', $inventoryableType)
            ->where('inventoryable_id', $inventoryableId)
            ->where('location_id', $locationId)
            ->first();

        return (int) ($level->quantity_on_hand ?? 0);
    }

    public function totalAvailable(string $inventoryableType, string $inventoryableId): int
    {
        return $this->stockQuery->getTotalAvailableFor($inventoryableType, $inventoryableId);
    }

    public function searchLevels(string $search): array
    {
        return $this->levelQuery()
            ->where(function (Builder $query) use ($search): void {
                $query->whereRaw(
                    'CAST(inventoryable_id AS TEXT) ILIKE ? ' . LikeSearch::escapeClause(),
                    [LikeSearch::contains($search)],
                );

                $pattern = LikeSearch::contains($search);
                LikeSearch::orWhereLike($query, 'inventoryable_type', $pattern);
                $query->orWhereHas('location', fn (Builder $location) => LikeSearch::whereLike($location, 'name', $pattern));
            })
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (InventoryLevel $level): array => [$level->id => $this->levelLabel($level)])
            ->all();
    }

    public function levelLabelForMutation(string $levelId): ?string
    {
        $level = $this->levelQuery()->whereKey($levelId)->first();

        return $level === null ? null : $this->levelLabel($level);
    }

    public function ownerScopingEnabled(): bool
    {
        return InventoryOwnerScope::isEnabled();
    }

    public function inventoryComponentIdentityAvailable(string $inventoryableType, string $inventoryableId): bool
    {
        $model = CompositeComponents::resolveInventoryIdentity($inventoryableType, $inventoryableId);

        return $model !== null && $model->getMorphClass() === $inventoryableType;
    }

    public function activeLocationForOwner(string $locationId, ?string $ownerType, string | int | null $ownerId): ?InventoryLocationData
    {
        try {
            $owner = OwnerContext::fromTypeAndIdOrFail($ownerType, $ownerId);
        } catch (Throwable) {
            return null;
        }

        $location = OwnerContext::withOwner(
            $owner,
            static fn (): ?InventoryLocation => InventoryOwnerScope::forMutation(
                InventoryLocation::query()
            )->whereKey($locationId)->where('is_active', true)->first(),
        );

        return $location instanceof InventoryLocation ? $this->locationData($location) : null;
    }

    public function canFulfillOrderAtLocation(string $orderId, string $locationId): bool
    {
        $order = Order::query()->findOrFail($orderId);
        $owner = OwnerContext::fromTypeAndIdOrFail($order->owner_type, $order->owner_id);
        $service = $this->fulfillmentLocations;

        $canFulfill = OwnerContext::withOwner(
            $owner,
            static fn (): bool => $service->canFulfillAtLocation($order, $locationId),
        );

        return $canFulfill === true;
    }

    public function bestFulfillmentLocationForOrder(string $orderId): ?InventoryLocationData
    {
        $order = Order::query()->findOrFail($orderId);
        $owner = OwnerContext::fromTypeAndIdOrFail($order->owner_type, $order->owner_id);
        $service = $this->fulfillmentLocations;

        $location = OwnerContext::withOwner(
            $owner,
            static fn (): ?InventoryLocation => $service->getBestFulfillmentLocation($order),
        );

        return $location instanceof InventoryLocation ? $this->locationData($location) : null;
    }

    public function receiveStock(string $inventoryableType, string $inventoryableId, string $locationId, int $quantity, ?string $reason, ?string $note, ?string $userId, ?string $occurredAt): InventoryMovementData
    {
        return $this->movementData($this->inventory->receive(
            model: $this->item($inventoryableType, $inventoryableId),
            locationId: $locationId,
            quantity: $quantity,
            reason: $reason,
            note: $note,
            userId: $userId,
            occurredAt: $occurredAt === null ? null : CarbonImmutable::parse($occurredAt),
        ));
    }

    public function receiveStockAtDefault(string $inventoryableType, string $inventoryableId, int $quantity, ?string $reason, ?string $note, ?string $userId): InventoryMovementData
    {
        return $this->movementData($this->inventory->receiveAtDefault(
            model: $this->item($inventoryableType, $inventoryableId),
            quantity: $quantity,
            reason: $reason,
            note: $note,
            userId: $userId,
        ));
    }

    public function shipStock(string $inventoryableType, string $inventoryableId, string $locationId, int $quantity, ?string $reason, ?string $note, ?string $userId, ?string $occurredAt): InventoryMovementData
    {
        return $this->movementData($this->inventory->ship(
            model: $this->item($inventoryableType, $inventoryableId),
            locationId: $locationId,
            quantity: $quantity,
            reason: $reason,
            note: $note,
            userId: $userId,
            occurredAt: $occurredAt === null ? null : CarbonImmutable::parse($occurredAt),
        ));
    }

    public function transferStock(string $inventoryableType, string $inventoryableId, string $fromLocationId, string $toLocationId, int $quantity, ?string $note, ?string $userId): InventoryMovementData
    {
        return $this->movementData($this->inventory->transfer(
            model: $this->item($inventoryableType, $inventoryableId),
            fromLocationId: $fromLocationId,
            toLocationId: $toLocationId,
            quantity: $quantity,
            note: $note,
            userId: $userId,
        ));
    }

    public function adjustStock(string $inventoryableType, string $inventoryableId, string $locationId, int $newQuantity, ?string $reason, ?string $note, ?string $userId): InventoryMovementData
    {
        return $this->movementData($this->inventory->adjust(
            model: $this->item($inventoryableType, $inventoryableId),
            locationId: $locationId,
            newQuantity: $newQuantity,
            reason: $reason,
            note: $note,
            userId: $userId,
        ));
    }

    public function bootstrapStockAtDefault(string $inventoryableType, string $inventoryableId, int $minimumOnHand, ?string $reason, ?string $note): void
    {
        if (! Schema::hasTable((new InventoryLevel)->getTable())) {
            return;
        }

        $this->inventory->bootstrapAtDefault($this->item($inventoryableType, $inventoryableId), $minimumOnHand, $reason, $note);
    }

    public function overview(): array
    {
        return $this->stockLevelReport->getOverview();
    }

    public function movementStats(int $days = 30): array
    {
        return $this->movementAnalysisReport->getStats($days);
    }

    public function lowInventoryCount(?int $threshold = null): int
    {
        return $this->stockLevelReport->getLowInventoryCount($threshold);
    }

    public function outOfStockCount(): int
    {
        return $this->stockLevelReport->getOutOfStockCount();
    }

    public function lowStockCount(): int
    {
        return $this->stockLevelReport->getLowStockCount();
    }

    public function abcAnalysis(): array
    {
        return array_values($this->stockLevelReport->getAbcAnalysis()->values()->all());
    }

    public function dailyMovementTrends(): array
    {
        return array_values($this->movementAnalysisReport->getDailyMovementTrends()->values()->all());
    }

    private function location(string $locationId): InventoryLocation
    {
        return InventoryLocation::query()->findOrFail($locationId);
    }

    private function level(string $levelId): InventoryLevel
    {
        return InventoryLevel::query()->findOrFail($levelId);
    }

    private function item(string $type, string $id): Model
    {
        $class = Relation::getMorphedModel($type) ?? $type;

        if (! is_a($class, Model::class, true)) {
            throw new InvalidArgumentException('Inventory item no longer exists');
        }

        $item = $class::query()->find($id);

        if (! $item instanceof Model) {
            throw new InvalidArgumentException('Inventory item no longer exists');
        }

        return $item;
    }

    /** @return Builder<InventoryLevel> */
    private function levelQuery(): Builder
    {
        return InventoryOwnerScope::forMutation(InventoryLevel::query())
            ->whereHas('location', fn (Builder $query): Builder => InventoryOwnerScope::forMutation($query))
            ->with('location');
    }

    private function levelLabel(InventoryLevel $level): string
    {
        return class_basename($level->inventoryable_type) . ' ' . $level->inventoryable_id . ' — ' . $level->location->name;
    }

    private function locationData(InventoryLocation $location): InventoryLocationData
    {
        return new InventoryLocationData(
            id: (string) $location->getKey(),
            name: (string) $location->name,
            code: (string) $location->code,
            line1: $location->line1,
            line2: $location->line2,
            city: $location->city,
            state: $location->state,
            postcode: $location->postcode,
            country: $location->country,
        );
    }

    private function levelData(InventoryLevel $level): InventoryLevelData
    {
        return new InventoryLevelData(
            id: (string) $level->getKey(),
            inventoryableType: (string) $level->inventoryable_type,
            inventoryableId: (string) $level->inventoryable_id,
            locationId: (string) $level->location_id,
            quantityOnHand: (int) $level->quantity_on_hand,
            quantityReserved: (int) $level->quantity_reserved,
            reorderPoint: (int) $level->reorder_point,
        );
    }

    private function movementData(InventoryMovement $movement): InventoryMovementData
    {
        $type = $movement->type;

        return new InventoryMovementData(
            id: (string) $movement->getKey(),
            type: $type instanceof BackedEnum ? $type->value : (string) $type,
            quantityBefore: (int) $movement->quantity_before,
            quantityAfter: (int) $movement->quantity_after,
        );
    }

    public function syncDefaultInventoryQuantity(string $inventoryableType, string $inventoryableId, int $quantity): void
    {
        $this->setDefaultInventoryQuantity->execute(
            $this->inventoryableModel($inventoryableType, $inventoryableId),
            $quantity,
        );
    }

    public function shipFromDefaultInventory(string $inventoryableType, string $inventoryableId, int $quantity, string $reason, ?string $reference = null): void
    {
        $this->inventory->shipFromDefault(
            $this->inventoryableModel($inventoryableType, $inventoryableId),
            $quantity,
            $reason,
            $reference,
        );
    }

    public function restoredInventoryQuantity(string $inventoryableType, string $inventoryableId, string $reason): int
    {
        return (int) InventoryMovement::query()
            ->where('type', MovementType::Receipt->value)
            ->where('reason', $reason)
            ->where('inventoryable_type', $inventoryableType)
            ->where('inventoryable_id', $inventoryableId)
            ->sum('quantity');
    }

    public function restoredInventoryQuantitiesByLocation(string $inventoryableType, string $inventoryableId, string $reason): array
    {
        $rows = InventoryMovement::query()
            ->where('type', MovementType::Receipt->value)
            ->where('reason', $reason)
            ->where('inventoryable_type', $inventoryableType)
            ->where('inventoryable_id', $inventoryableId)
            ->whereNotNull('to_location_id')
            ->selectRaw('to_location_id, SUM(quantity) as restored_quantity')
            ->groupBy('to_location_id')
            ->pluck('restored_quantity', 'to_location_id')
            ->all();

        $quantities = [];

        foreach ($rows as $locationId => $quantity) {
            $quantities[(string) $locationId] = (int) $quantity;
        }

        return $quantities;
    }

    public function inventoryShipmentsForReferences(string $inventoryableType, string $inventoryableId, array $references): array
    {
        $shipments = InventoryMovement::query()
            ->where('type', MovementType::Shipment->value)
            ->whereIn('reference', $references)
            ->where('inventoryable_type', $inventoryableType)
            ->where('inventoryable_id', $inventoryableId)
            ->orderBy('created_at')
            ->get();

        return array_values($shipments
            ->map(static fn (InventoryMovement $shipment): InventoryShipmentData => new InventoryShipmentData(
                fromLocationId: $shipment->from_location_id !== null ? (string) $shipment->from_location_id : null,
                quantity: (int) $shipment->quantity,
            ))
            ->all());
    }

    private function inventoryableModel(string $inventoryableType, string $inventoryableId): Model
    {
        $class = Relation::getMorphedModel($inventoryableType) ?? $inventoryableType;

        if (! is_string($class) || ! is_a($class, Model::class, true)) {
            throw new InvalidArgumentException('The inventoryable type does not resolve to an Eloquent model.');
        }

        return $class::query()->findOrFail($inventoryableId);
    }
}
