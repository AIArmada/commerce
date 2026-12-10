<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Persistence;

use AIArmada\Inventory\Enums\MovementType;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Stock\Models\InventoryMovement;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final readonly class InventoryLevelStore
{
    public function getOrCreate(Model $model, string $locationId): InventoryLevel
    {
        if (! InventoryOwnerScope::forMutation(InventoryLocation::query())->whereKey($locationId)->exists()) {
            throw new InvalidArgumentException('Invalid location for current owner');
        }

        $identity = [
            'inventoryable_type' => $model->getMorphClass(),
            'inventoryable_id' => $model->getKey(),
            'location_id' => $locationId,
        ];

        $level = InventoryOwnerScope::forMutation(InventoryLevel::query())->firstOrCreate($identity);

        if (! $level->exists) {
            throw new RuntimeException('Inventory level creation was cancelled.');
        }

        return $level;
    }

    /** @param array<string, mixed> $values */
    public function getOrCreateForIdentity(string $inventoryableType, string $inventoryableId, string $locationId, array $values = []): InventoryLevel
    {
        return InventoryLevel::query()->firstOrCreate([
            'inventoryable_type' => $inventoryableType,
            'inventoryable_id' => $inventoryableId,
            'location_id' => $locationId,
        ], $values);
    }

    public function saveBalances(InventoryLevel $level, int $onHand, int $reserved): bool
    {
        if ($onHand < $reserved || $reserved < 0) {
            throw new InvalidArgumentException('On-hand quantity cannot be less than reserved stock.');
        }

        return InventoryLevelWriteGuard::run($level, 'balance', fn (): bool => $level->forceFill([
            'quantity_on_hand' => $onHand,
            'quantity_reserved' => $reserved,
        ])->save());
    }

    /** @param array<string, mixed> $settings */
    public function saveSettings(InventoryLevel $level, array $settings): bool
    {
        $old = $level->quantity_on_hand;
        $saved = array_key_exists('quantity_on_hand', $settings)
            ? InventoryLevelWriteGuard::run($level, 'balance', fn (): bool => $level->update($settings))
            : $level->update($settings);

        if ($saved && $old !== $level->quantity_on_hand) {
            $this->recordAdjustment($level, $old, $level->quantity_on_hand);
        }

        return $saved;
    }

    public function delete(InventoryLevel $level): bool
    {
        return InventoryLevelWriteGuard::run($level, 'delete', fn (): bool => $level->delete() === true);
    }

    private function recordAdjustment(InventoryLevel $level, int $old, int $new): void
    {
        $difference = $new - $old;

        $movement = InventoryMovement::create([
            'inventoryable_type' => $level->inventoryable_type,
            'inventoryable_id' => $level->inventoryable_id,
            'from_location_id' => $difference < 0 ? $level->location_id : null,
            'to_location_id' => $difference > 0 ? $level->location_id : null,
            'quantity' => abs($difference),
            'quantity_before' => $old,
            'quantity_after' => $new,
            'type' => MovementType::Adjustment->value,
            'reason' => 'direct-level-update',
            'note' => sprintf('Direct level update from %d to %d', $old, $new),
            'occurred_at' => CarbonImmutable::now(),
        ]);

        if (! $movement->exists) {
            throw new RuntimeException('Inventory movement creation was cancelled.');
        }
    }
}
