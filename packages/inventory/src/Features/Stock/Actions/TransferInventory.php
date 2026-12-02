<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Actions;

use AIArmada\Inventory\Enums\MovementType;
use AIArmada\Inventory\Exceptions\InsufficientInventoryException;
use AIArmada\Inventory\Features\Stock\Events\InventoryTransferred;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Stock\Models\InventoryMovement;
use AIArmada\Inventory\Features\Stock\Persistence\InventoryLevelStore;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class TransferInventory
{
    use AsAction;

    public function __construct(
        private readonly InventoryLevelStore $levels,
        private readonly CheckLowInventory $thresholds,
    ) {}

    public function handle(
        Model $model,
        string $fromLocationId,
        string $toLocationId,
        int $quantity,
        ?string $note = null,
        ?string $userId = null,
        ?DateTimeInterface $occurredAt = null,
    ): InventoryMovement {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Quantity must be positive');
        }

        if (! Str::isUuid($fromLocationId) || ! Str::isUuid($toLocationId)) {
            throw new InvalidArgumentException('Location IDs must be UUIDs');
        }

        $fromLocationId = mb_strtolower($fromLocationId);
        $toLocationId = mb_strtolower($toLocationId);

        if ($fromLocationId === $toLocationId) {
            throw new InvalidArgumentException('Source and destination locations must be different');
        }

        return (new InventoryLevel)->getConnection()->transaction(function () use ($model, $fromLocationId, $toLocationId, $quantity, $note, $userId, $occurredAt): InventoryMovement {
            if (InventoryOwnerScope::isEnabled()
                && InventoryOwnerScope::forMutation(InventoryLocation::query())->whereIn('id', [$fromLocationId, $toLocationId])->count() !== 2) {
                throw new AuthorizationException('Cross-owner inventory movements are not allowed.');
            }

            $this->levels->getOrCreate($model, $toLocationId);

            $levels = InventoryOwnerScope::forMutation(InventoryLevel::query())
                ->where('inventoryable_type', $model->getMorphClass())
                ->where('inventoryable_id', $model->getKey())
                ->whereIn('location_id', [$fromLocationId, $toLocationId])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('location_id');

            $fromLevel = $levels->get($fromLocationId);
            $toLevel = $levels->get($toLocationId);
            $available = $fromLevel->available ?? 0;

            if (! $fromLevel instanceof InventoryLevel || $available < $quantity) {
                throw InsufficientInventoryException::forLocation($fromLocationId, $quantity, $available);
            }

            if (! $toLevel instanceof InventoryLevel) {
                throw new InvalidArgumentException('Destination inventory level is not accessible.');
            }

            if (InventoryOwnerScope::isEnabled()
                && ($fromLevel->owner_type !== $toLevel->owner_type || (string) $fromLevel->owner_id !== (string) $toLevel->owner_id)) {
                throw new AuthorizationException('Cross-owner inventory movements are not allowed.');
            }

            $fromLevel->suppressLedgerAudit = true;
            $toLevel->suppressLedgerAudit = true;

            try {
                if (! $fromLevel->update(['quantity_on_hand' => $fromLevel->quantity_on_hand - $quantity])
                    || ! $toLevel->update(['quantity_on_hand' => $toLevel->quantity_on_hand + $quantity])) {
                    throw new RuntimeException('Inventory balance update was cancelled.');
                }
            } finally {
                $fromLevel->suppressLedgerAudit = false;
                $toLevel->suppressLedgerAudit = false;
            }

            $movement = InventoryMovement::create([
                'inventoryable_type' => $model->getMorphClass(),
                'inventoryable_id' => $model->getKey(),
                'from_location_id' => $fromLocationId,
                'to_location_id' => $toLocationId,
                'quantity' => $quantity,
                'type' => MovementType::Transfer->value,
                'user_id' => $userId,
                'note' => $note,
                'occurred_at' => $occurredAt ?? CarbonImmutable::now(),
            ]);

            if (! $movement->exists) {
                throw new RuntimeException('Inventory movement creation was cancelled.');
            }

            Event::dispatch(new InventoryTransferred($model, $fromLevel, $toLevel, $movement));

            $this->thresholds->handle($model, $fromLevel);

            return $movement;
        });
    }
}
