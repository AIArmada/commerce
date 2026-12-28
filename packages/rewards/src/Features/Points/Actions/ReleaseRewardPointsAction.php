<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Points\Actions;

use AIArmada\Rewards\Enums\RewardPointLotStatus;
use AIArmada\Rewards\Enums\RewardPointMovementKind;
use AIArmada\Rewards\Features\Points\Models\RewardPointLot;
use AIArmada\Rewards\Features\Points\Models\RewardPointMovement;
use AIArmada\Rewards\Features\Points\Persistence\RewardPointBucketLock;
use AIArmada\Rewards\Features\Points\Persistence\RewardPointLotScope;
use AIArmada\Rewards\Features\Points\Queries\RewardPointLedger;
use AIArmada\Rewards\Persistence\RewardUniqueViolation;
use AIArmada\Rewards\Support\RewardOperationKeys;
use AIArmada\Rewards\Support\RewardPointInput;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Reservation release: returns the full reserved amount to available — unless
 * the lot has expired, in which case the release becomes an immediate expiry
 * movement (reserved value is never resurrected as spendable). Reserved lots
 * survive expiry until this linked fulfillment resolves. Replays are safe:
 * already-resolved reservations return their existing movements, and a
 * concurrent same-reservation release collapses onto the winner.
 *
 * @return list<RewardPointMovement>
 */
final readonly class ReleaseRewardPointsAction
{
    use AsAction;

    /**
     * @return list<RewardPointMovement>
     */
    public function handle(
        string $reservationKey,
        string $reason,
        ?CarbonInterface $occurredAt = null,
        string $actorType = 'system',
        ?string $actorId = null,
    ): array {
        RewardOperationKeys::assertValid($reservationKey);
        RewardPointInput::assertActor($actorType, $actorId);
        RewardPointInput::assertReason($reason);

        $occurred = $occurredAt === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::parse($occurredAt)->setTimezone('UTC');

        try {
            return DB::transaction(fn (): array => $this->attempt(
                $reservationKey,
                $reason,
                $occurred,
                $actorType,
                $actorId,
            ));
        } catch (QueryException $exception) {
            if (! RewardUniqueViolation::matches($exception)) {
                throw $exception;
            }

            $winner = array_values(RewardPointMovement::query()
                ->where('reservation_key', $reservationKey)
                ->whereIn('kind', [
                    RewardPointMovementKind::Release,
                    RewardPointMovementKind::Expire,
                    RewardPointMovementKind::Debit,
                ])
                ->orderBy('operation_key')
                ->get()
                ->all());

            if ($winner !== []) {
                RewardPointLotScope::assertMovementLotsAccessible($winner);

                return $winner;
            }

            throw $exception;
        }
    }

    /**
     * @return list<RewardPointMovement>
     */
    private function attempt(
        string $reservationKey,
        string $reason,
        CarbonImmutable $occurred,
        string $actorType,
        ?string $actorId,
    ): array {
        $preview = RewardPointMovement::query()
            ->where('kind', RewardPointMovementKind::Reserve)
            ->where('reservation_key', $reservationKey)
            ->orderBy('id')
            ->get();

        if ($preview->isEmpty()) {
            throw new InvalidArgumentException('Unknown reservation key.');
        }

        $previewLotIds = array_values(array_unique($preview->map(
            static fn (RewardPointMovement $movement): string => (string) $movement->lot_id
        )->all()));

        sort($previewLotIds);

        $previewLots = RewardPointLot::query()
            ->whereIn('id', $previewLotIds)
            ->get(['id', 'recipient_type', 'recipient_id', 'family_key', 'unit']);

        if ($previewLots->count() !== count($previewLotIds)) {
            throw new InvalidArgumentException('Reservation lot is missing.');
        }

        RewardPointBucketLock::lockMany(array_values($previewLots->map(
            static fn (RewardPointLot $lot): array => [
                'recipient_type' => (string) $lot->recipient_type,
                'recipient_id' => (string) $lot->recipient_id,
                'family_key' => (string) $lot->family_key,
                'unit' => (string) $lot->unit,
            ]
        )->all()));

        $lots = RewardPointLot::query()
            ->whereIn('id', $previewLotIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (RewardPointLot $lot): string => (string) $lot->getKey());

        if ($lots->count() !== count($previewLotIds)) {
            throw new InvalidArgumentException('Reservation lot is missing.');
        }

        RewardPointLotScope::assertAccessible($lots);

        $reserves = RewardPointMovement::query()
            ->where('kind', RewardPointMovementKind::Reserve)
            ->where('reservation_key', $reservationKey)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($reserves->isEmpty()) {
            throw new InvalidArgumentException('Unknown reservation key.');
        }

        $resolved = RewardPointMovement::query()
            ->whereIn('linked_movement_id', $reserves->map(fn (RewardPointMovement $m): string => (string) $m->getKey())->all())
            ->whereIn('kind', [RewardPointMovementKind::Release, RewardPointMovementKind::Expire, RewardPointMovementKind::Debit])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $resolvedIds = $resolved->map(fn (RewardPointMovement $m): string => (string) $m->linked_movement_id)->all();
        $pending = $reserves->reject(fn (RewardPointMovement $m): bool => in_array((string) $m->getKey(), $resolvedIds, true));

        if ($pending->isEmpty()) {
            return array_values($resolved->sortBy(fn (RewardPointMovement $m): string => $m->operation_key)->all());
        }

        $created = [];

        foreach ($pending as $reserve) {
            $lot = $lots->get((string) $reserve->lot_id);

            if (! $lot instanceof RewardPointLot) {
                throw new InvalidArgumentException('Reservation lot is missing.');
            }

            $expired = $lot->expires_at !== null
                && ! CarbonImmutable::parse($lot->expires_at)->setTimezone('UTC')->greaterThan($occurred);

            $created[] = RewardPointMovement::query()->create([
                'lot_id' => $lot->getKey(),
                'kind' => $expired ? RewardPointMovementKind::Expire : RewardPointMovementKind::Release,
                'delta' => (int) $reserve->delta,
                'operation_key' => RewardOperationKeys::reservationRelease($reservationKey, (string) $lot->getKey()),
                'aggregate_operation_key' => (string) $reserve->aggregate_operation_key,
                'linked_movement_id' => $reserve->getKey(),
                'reservation_key' => $reservationKey,
                'award_id' => $reserve->award_id,
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'reason' => RewardOperationKeys::bounded(($expired ? 'release-after-expiry:' : 'release:') . $reason),
                'occurred_at' => $occurred,
            ]);
        }

        $expiredLots = $lots->filter(
            static fn (RewardPointLot $lot): bool => $lot->expired_at !== null
                && $lot->status === RewardPointLotStatus::Open
        );

        if ($expiredLots->isNotEmpty()) {
            $allMovements = RewardPointMovement::query()
                ->whereIn('lot_id', $expiredLots->keys()->all())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->groupBy('lot_id');

            foreach ($expiredLots as $lot) {
                RewardPointLedger::settleExpiredLot(
                    $lot,
                    $allMovements->get((string) $lot->getKey(), new Collection),
                );
            }
        }

        return $created;
    }
}
