<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Benefits\Persistence;

use AIArmada\Rewards\Enums\RewardBenefitStockKind;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitItem;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitStockBucket;
use AIArmada\Rewards\Features\Benefits\Models\RewardBenefitStockMovement;
use AIArmada\Rewards\Persistence\RewardUniqueViolation;
use AIArmada\Rewards\Support\RewardLedgerEntries;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Benefit stock ledger: available units derive from immutable rows only.
 *
 * available = capacity + restock - reserved - consume, where
 * reserved = reserve - release - consume (consuming converts the hold,
 * so consumed units leave the reserved bucket). Writers hold the
 * item row lock before appending, and every availability DECISION reads
 * through lockedBalances(): the movement rows are locked, so the decision
 * is current on every isolation — a locking read of the item row alone
 * does not refresh a plain aggregate of movement rows under REPEATABLE
 * READ. Lock order: grant → item → stock movements → lots (sorted) →
 * point movements (sorted) → submission → leaf inserts. Redemption takes
 * item → stock → lots; fulfillment/cancel/expire/revoke take the grant
 * first and converge through the same suffix, so no path ever inverts.
 */
final class RewardBenefitStockLedger
{
    /**
     * @return array{capacity: int, reserved: int, consumed: int, available: int}
     */
    public static function balances(RewardBenefitItem $item): array
    {
        $byKind = RewardBenefitStockMovement::query()
            ->where('item_id', $item->getKey())
            ->selectRaw('kind, COALESCE(SUM(quantity), 0) as total')
            ->groupBy('kind')
            ->pluck('total', 'kind');

        $reserved = (int) ($byKind[RewardBenefitStockKind::Reserve->value] ?? 0)
            - (int) ($byKind[RewardBenefitStockKind::Release->value] ?? 0)
            - (int) ($byKind[RewardBenefitStockKind::Consume->value] ?? 0);
        $consumed = (int) ($byKind[RewardBenefitStockKind::Consume->value] ?? 0);
        $restocked = (int) ($byKind[RewardBenefitStockKind::Restock->value] ?? 0);
        $capacity = (int) $item->capacity;

        return [
            'capacity' => $capacity,
            'reserved' => $reserved,
            'consumed' => $consumed,
            'available' => $capacity + $restocked - $reserved - $consumed,
        ];
    }

    /**
     * Locking availability read for reservation decisions. The caller must
     * already hold the item row; this locks the item's bucket and returns
     * O(1) counters instead of locking or hydrating movement history.
     *
     * @return array{capacity: int, reserved: int, consumed: int, available: int}
     */
    public static function lockedBalances(RewardBenefitItem $item): array
    {
        return self::snapshot($item, self::lockBucket((string) $item->getKey()));
    }

    /**
     * @return array{capacity: int, reserved: int, consumed: int, available: int}
     */
    private static function snapshot(RewardBenefitItem $item, RewardBenefitStockBucket $bucket): array
    {
        $capacity = (int) $item->capacity;
        $reserved = (int) $bucket->reserved_units;
        $consumed = (int) $bucket->consumed_units;
        $restocked = (int) $bucket->restocked_units;

        return [
            'capacity' => $capacity,
            'reserved' => $reserved,
            'consumed' => $consumed,
            'available' => $capacity + $restocked - $reserved - $consumed,
        ];
    }

    private static function lockBucket(string $itemId): RewardBenefitStockBucket
    {
        $existing = RewardBenefitStockBucket::query()->where('item_id', $itemId)->first();

        if ($existing instanceof RewardBenefitStockBucket) {
            return RewardBenefitStockBucket::query()->whereKey($existing->getKey())->lockForUpdate()->firstOrFail();
        }

        $byKind = RewardBenefitStockMovement::query()
            ->where('item_id', $itemId)
            ->selectRaw('kind, COALESCE(SUM(quantity), 0) as total')
            ->groupBy('kind')
            ->toBase()
            ->pluck('total', 'kind');

        $reserved = (int) ($byKind[RewardBenefitStockKind::Reserve->value] ?? 0)
            - (int) ($byKind[RewardBenefitStockKind::Release->value] ?? 0)
            - (int) ($byKind[RewardBenefitStockKind::Consume->value] ?? 0);
        $consumed = (int) ($byKind[RewardBenefitStockKind::Consume->value] ?? 0);
        $restocked = (int) ($byKind[RewardBenefitStockKind::Restock->value] ?? 0);

        $now = CarbonImmutable::now('UTC');

        RewardBenefitStockBucket::query()->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'item_id' => $itemId,
            'reserved_units' => $reserved,
            'consumed_units' => $consumed,
            'restocked_units' => $restocked,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return RewardBenefitStockBucket::query()->where('item_id', $itemId)->lockForUpdate()->firstOrFail();
    }

    private static function applyMovement(RewardBenefitStockBucket $bucket, RewardBenefitStockKind $kind, int $quantity): void
    {
        $reserved = (int) $bucket->reserved_units;
        $consumed = (int) $bucket->consumed_units;
        $restocked = (int) $bucket->restocked_units;

        if ($kind === RewardBenefitStockKind::Consume) {
            $reserved -= $quantity;
            $consumed += $quantity;
        } elseif ($kind === RewardBenefitStockKind::Reserve) {
            $reserved += $quantity;
        } elseif ($kind === RewardBenefitStockKind::Release) {
            $reserved -= $quantity;
        } else {
            $restocked += $quantity;
        }

        $bucket->forceFill([
            'reserved_units' => $reserved,
            'consumed_units' => $consumed,
            'restocked_units' => $restocked,
        ])->save();
    }

    public static function append(
        RewardBenefitStockKind $kind,
        string $movementKey,
        string $itemId,
        int $quantity,
        ?string $grantId,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        CarbonImmutable $decided,
    ): RewardBenefitStockMovement {
        if ($movementKey === '' || mb_strlen($movementKey) > 191) {
            throw new InvalidArgumentException('Stock movement key must be 1..191 characters.');
        }

        if ($quantity <= 0) {
            throw new InvalidArgumentException('Stock movement quantity must be positive.');
        }

        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);

        $bucket = self::lockBucket($itemId);

        try {
            $movement = DB::transaction(static fn (): RewardBenefitStockMovement => RewardBenefitStockMovement::query()->create([
                'movement_key' => $movementKey,
                'item_id' => $itemId,
                'kind' => $kind,
                'grant_id' => $grantId,
                'quantity' => $quantity,
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'actor_role' => $actorRole,
                'decided_at' => $decided,
            ]), 1);
        } catch (QueryException $exception) {
            if (! RewardUniqueViolation::matches($exception)) {
                throw $exception;
            }

            $existing = RewardBenefitStockMovement::query()
                ->where('movement_key', $movementKey)
                ->lockForUpdate()
                ->first();

            if ($existing instanceof RewardBenefitStockMovement
                && $existing->kind === $kind
                && (int) $existing->quantity === $quantity
                && (string) $existing->item_id === $itemId
                && $existing->grant_id === $grantId
            ) {
                return $existing;
            }

            throw new InvalidArgumentException('Stock movement key is already bound to different terms; supply a fresh key.', 0, $exception);
        }

        self::applyMovement($bucket, $kind, $quantity);

        return $movement;
    }
}
