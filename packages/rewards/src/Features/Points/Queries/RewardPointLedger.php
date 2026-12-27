<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Points\Queries;

use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Rewards\Data\RewardPointBuckets;
use AIArmada\Rewards\Enums\RewardPointLotStatus;
use AIArmada\Rewards\Enums\RewardPointMovementKind;
use AIArmada\Rewards\Features\Points\Models\RewardPointLot;
use AIArmada\Rewards\Features\Points\Models\RewardPointMovement;
use AIArmada\Rewards\Features\Points\Persistence\RewardPointLotScope;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Shared point-lot reader and deterministic allocator.
 *
 * All balance math reconciles from persisted movements — lots carry no cached
 * counters. Callers lock candidate lots (sorted by id) before allocating;
 * allocation order itself is oldest-expiring-first for determinism.
 */
final class RewardPointLedger
{
    /**
     * @return Collection<int, RewardPointLot>
     */
    public static function lockCandidateLots(
        string $recipientType,
        string $recipientId,
        string $familyKey,
        string $unit,
        ?CarbonImmutable $asOf = null,
    ): Collection {
        $asOf ??= CarbonImmutable::now('UTC');
        $lotTable = (new RewardPointLot)->getTable();
        $movementTable = (new RewardPointMovement)->getTable();

        $availableSql = new IdentifierExpression(
            'COALESCE((SELECT SUM(CASE WHEN m.kind IN (?, ?, ?) THEN m.delta WHEN m.kind IN (?, ?) THEN -m.delta ELSE 0 END) FROM %1$s WHERE m.lot_id = %2$s), 0) - COALESCE((SELECT SUM(r.delta) FROM %3$s WHERE r.lot_id = %2$s AND r.kind = ? AND NOT EXISTS (SELECT 1 FROM %4$s WHERE x.linked_movement_id = r.id)), 0) > 0',
            [$movementTable . ' as m', $lotTable . '.id', $movementTable . ' as r', $movementTable . ' as x'],
            [0, 2, 3],
        );

        $query = RewardPointLot::query()
            ->where('recipient_type', $recipientType)
            ->where('recipient_id', $recipientId)
            ->where('family_key', $familyKey)
            ->where('unit', $unit)
            ->where('status', RewardPointLotStatus::Open)
            ->where('available_at', '<=', $asOf)
            ->where(static fn (Builder $query): Builder => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>', $asOf))
            ->whereRaw($availableSql, [
                RewardPointMovementKind::Credit->value,
                RewardPointMovementKind::Refund->value,
                RewardPointMovementKind::Adjust->value,
                RewardPointMovementKind::Debit->value,
                RewardPointMovementKind::Expire->value,
                RewardPointMovementKind::Reserve->value,
            ]);

        RewardPointLotScope::constrainLedgerQuery($query->getQuery());

        $lots = $query->orderBy('id')->lockForUpdate()->get();

        RewardPointLotScope::assertAccessible($lots);

        return $lots;
    }

    public static function isExpired(RewardPointLot $lot, CarbonImmutable $asOf): bool
    {
        if ($lot->expires_at === null) {
            return false;
        }

        return ! CarbonImmutable::parse($lot->expires_at)->setTimezone('UTC')->greaterThan($asOf);
    }

    /**
     * Unreserved residual regardless of expiry: credited + adjust - spent -
     * reserved - expired. Used by the expiry job to materialize the exact
     * remainder once; never used for spending decisions.
     *
     * @param  Collection<int, RewardPointMovement>  $movements
     */
    public static function unreservedResidual(RewardPointLot $lot, Collection $movements): int
    {
        $credited = self::sumKind($movements, [RewardPointMovementKind::Credit, RewardPointMovementKind::Refund]);
        $adjusts = self::sumKind($movements, [RewardPointMovementKind::Adjust]);
        $spent = self::sumKind($movements, [RewardPointMovementKind::Debit]);
        $expired = self::sumKind($movements, [RewardPointMovementKind::Expire]);

        return $credited + $adjusts - $spent - self::activeReserved($lot, $movements) - $expired;
    }

    /**
     * Spendable availability at the decision boundary. Expired lots return 0
     * without any cron prerequisite; already-reserved obligations survive
     * expiry until release/capture resolves them (they live in the reserved
     * bucket, never in available).
     *
     * @param  Collection<int, RewardPointMovement>  $movements
     */
    public static function lotAvailable(RewardPointLot $lot, Collection $movements, CarbonImmutable $asOf): int
    {
        $availableAt = CarbonImmutable::parse($lot->available_at)->setTimezone('UTC');

        if ($availableAt->greaterThan($asOf)) {
            return 0;
        }

        if (self::isExpired($lot, $asOf)) {
            return 0;
        }

        return self::unreservedResidual($lot, $movements);
    }

    /**
     * @param  Collection<int, RewardPointMovement>  $movements
     */
    public static function settleExpiredLot(RewardPointLot $lot, Collection $movements): void
    {
        if ($lot->expired_at === null || $lot->status !== RewardPointLotStatus::Open) {
            return;
        }

        if (self::activeReserved($lot, $movements) === 0) {
            $lot->forceFill(['status' => RewardPointLotStatus::Expired])->save();
        }
    }

    /**
     * @param  Collection<int, RewardPointMovement>  $movements
     */
    public static function activeReserved(RewardPointLot $lot, Collection $movements): int
    {
        $lotMovements = $movements->filter(
            fn (RewardPointMovement $movement): bool => (string) $movement->lot_id === (string) $lot->getKey()
        );
        $linked = [];

        foreach ($lotMovements as $movement) {
            if ($movement->linked_movement_id !== null) {
                $linked[(string) $movement->linked_movement_id] = true;
            }
        }

        return (int) $lotMovements
            ->filter(fn (RewardPointMovement $movement): bool => $movement->kind === RewardPointMovementKind::Reserve)
            ->reject(fn (RewardPointMovement $movement): bool => isset($linked[(string) $movement->getKey()]))
            ->sum('delta');
    }

    /**
     * Enum-safe collection sum: Eloquent casts kind to an enum instance, so
     * string comparisons would silently match nothing and zero the buckets.
     *
     * @param  Collection<int, RewardPointMovement>  $movements
     * @param  list<RewardPointMovementKind>  $kinds
     */
    public static function sumKind(Collection $movements, array $kinds): int
    {
        return (int) $movements
            ->filter(fn (RewardPointMovement $movement): bool => in_array($movement->kind, $kinds, true))
            ->sum('delta');
    }

    /**
     * Deterministic oldest-expiring-first order: expiry ascending (never-
     * expiring lots last), then credited time, then lot id as the total
     * tiebreak. An explicit comparator keeps the order total and portable.
     *
     * @param  Collection<int, RewardPointLot>  $lots
     * @return Collection<int, RewardPointLot>
     */
    public static function oldestExpiringFirst(Collection $lots): Collection
    {
        return $lots->sort(static function (RewardPointLot $a, RewardPointLot $b): int {
            $aExpiry = $a->expires_at === null
                ? PHP_INT_MAX
                : CarbonImmutable::parse($a->expires_at)->getTimestamp();
            $bExpiry = $b->expires_at === null
                ? PHP_INT_MAX
                : CarbonImmutable::parse($b->expires_at)->getTimestamp();

            if ($aExpiry !== $bExpiry) {
                return $aExpiry <=> $bExpiry;
            }

            $aCredited = CarbonImmutable::parse($a->credited_at)->getTimestamp();
            $bCredited = CarbonImmutable::parse($b->credited_at)->getTimestamp();

            if ($aCredited !== $bCredited) {
                return $aCredited <=> $bCredited;
            }

            return strcmp((string) $a->getKey(), (string) $b->getKey());
        })->values();
    }

    /**
     * @param  Collection<int, RewardPointLot>  $lots
     * @param  Collection<int, RewardPointMovement>  $movements
     * @return array<string, int> lotId => points
     */
    public static function allocate(Collection $lots, Collection $movements, int $points, CarbonImmutable $asOf): array
    {
        $remaining = $points;
        $plan = [];
        $movementsByLot = $movements->groupBy('lot_id');

        foreach (self::oldestExpiringFirst($lots) as $lot) {
            if ($remaining <= 0) {
                break;
            }

            $available = self::lotAvailable(
                $lot,
                $movementsByLot->get((string) $lot->getKey(), new Collection),
                $asOf,
            );

            if ($available <= 0) {
                continue;
            }

            $take = min($available, $remaining);
            $plan[(string) $lot->getKey()] = $take;
            $remaining -= $take;
        }

        return $remaining > 0 ? [] : $plan;
    }

    public static function balancesFor(
        string $recipientType,
        string $recipientId,
        string $familyKey,
        string $unit,
        CarbonImmutable $asOf,
    ): RewardPointBuckets {
        $lotTable = (new RewardPointLot)->getTable();
        $movementTable = (new RewardPointMovement)->getTable();

        $reservedSql = new IdentifierExpression(
            '(SELECT COALESCE(SUM(r.delta), 0) FROM %s WHERE r.lot_id = l.id AND r.kind = ? AND NOT EXISTS (SELECT 1 FROM %s WHERE x.linked_movement_id = r.id))',
            [$movementTable . ' as r', $movementTable . ' as x'],
            [0, 1],
        );

        $query = DB::table($lotTable . ' as l')
            ->where('l.recipient_type', $recipientType)
            ->where('l.recipient_id', $recipientId)
            ->where('l.family_key', $familyKey)
            ->where('l.unit', $unit);

        RewardPointLotScope::constrainLedgerQuery($query, 'l.');

        $rows = $query->leftJoin($movementTable . ' as m', 'm.lot_id', '=', 'l.id')
            ->groupBy('l.id', 'l.available_at', 'l.expires_at', 'l.program_id', 'l.award_id', 'l.owner_scope')
            ->addSelect(new IdentifierExpression(
                'l.id, l.program_id, l.award_id, l.available_at, l.expires_at, l.owner_scope,'
                . ' COALESCE(SUM(CASE WHEN m.kind IN (?, ?, ?) THEN m.delta'
                . ' WHEN m.kind IN (?, ?) THEN -m.delta ELSE 0 END), 0) AS residual_excluding_reserve,'
                . ' COALESCE(SUM(CASE WHEN m.kind = ? THEN m.delta ELSE 0 END), 0) AS spent_sum,'
                . ' COALESCE(SUM(CASE WHEN m.kind = ? THEN m.delta ELSE 0 END), 0) AS expired_sum,'
                . ' %s AS reserved',
                [$reservedSql],
            ))
            ->addBinding([
                RewardPointMovementKind::Credit->value,
                RewardPointMovementKind::Refund->value,
                RewardPointMovementKind::Adjust->value,
                RewardPointMovementKind::Debit->value,
                RewardPointMovementKind::Expire->value,
                RewardPointMovementKind::Debit->value,
                RewardPointMovementKind::Expire->value,
                RewardPointMovementKind::Reserve->value,
            ], 'select')
            ->get();

        if ($rows->isEmpty()) {
            return new RewardPointBuckets;
        }

        if (OwnerScopeConfigFactory::fromConfig('rewards.owner')->enabled) {
            foreach ($rows as $row) {
                if ($row->owner_scope !== RewardPointLotScope::currentOwnerScope()) {
                    throw new AuthorizationException('Point lot belongs to a different owner scope.');
                }
            }
        }

        RewardPointLotScope::assertScopeIds(
            array_values($rows->pluck('award_id')->filter()->map(static fn (mixed $id): string => (string) $id)->unique()->all()),
            array_values($rows->pluck('program_id')->filter()->map(static fn (mixed $id): string => (string) $id)->unique()->all()),
        );

        $buckets = ['pending' => 0, 'available' => 0, 'reserved' => 0, 'spent' => 0, 'expired' => 0];

        foreach ($rows as $row) {
            $availableAt = CarbonImmutable::parse((string) $row->available_at)->setTimezone('UTC');
            $reserved = (int) $row->reserved;
            $residual = (int) $row->residual_excluding_reserve - $reserved;
            $spent = (int) $row->spent_sum;
            $expired = (int) $row->expired_sum;

            if ($availableAt->greaterThan($asOf)) {
                $buckets['pending'] += $residual;
            } elseif ($row->expires_at !== null
                && ! CarbonImmutable::parse((string) $row->expires_at)->setTimezone('UTC')->greaterThan($asOf)) {
                $buckets['expired'] += $residual;
            } else {
                $buckets['available'] += $residual;
            }

            $buckets['reserved'] += $reserved;
            $buckets['spent'] += $spent;
            $buckets['expired'] += $expired;
        }

        return RewardPointBuckets::fromArray($buckets);
    }
}
