<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Points\Actions;

use AIArmada\Rewards\Data\RewardReservationSubmissionStatus;
use AIArmada\Rewards\Enums\RewardPointMovementKind;
use AIArmada\Rewards\Features\Points\Models\RewardPointLot;
use AIArmada\Rewards\Features\Points\Models\RewardPointMovement;
use AIArmada\Rewards\Features\Points\Models\RewardPointReservationSubmission;
use AIArmada\Rewards\Features\Points\Persistence\RewardPointLotScope;
use AIArmada\Rewards\Support\RewardOperationKeys;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class MarkRewardReservationSubmittedAction
{
    use AsAction;

    public function handle(
        string $reservationKey,
        string $status,
        ?string $reference = null,
        ?CarbonInterface $at = null,
    ): RewardPointReservationSubmission {
        RewardOperationKeys::assertValid($reservationKey);

        if (RewardReservationSubmissionStatus::tryFrom($status) === null) {
            throw new InvalidArgumentException('Unknown reservation submission status.');
        }

        if ($reference !== null && ($reference === '' || mb_strlen($reference) > 191)) {
            throw new InvalidArgumentException('Submission reference must be null or 1..191 characters.');
        }

        $stamped = $at === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::parse($at)->setTimezone('UTC');

        return DB::transaction(function () use ($reservationKey, $status, $reference, $stamped): RewardPointReservationSubmission {
            $failed = $status === RewardReservationSubmissionStatus::Failed->value;
            $hasLedgerPieces = $this->authorizeReservationLots($reservationKey, ! $failed);

            $existing = RewardPointReservationSubmission::query()
                ->where('reservation_key', $reservationKey)
                ->lockForUpdate()
                ->first();

            if ($hasLedgerPieces && ! $failed && ! $existing instanceof RewardPointReservationSubmission) {
                $this->assertPendingPieces($reservationKey);
            }

            if (! $existing instanceof RewardPointReservationSubmission) {
                return RewardPointReservationSubmission::query()->create([
                    'reservation_key' => $reservationKey,
                    'status' => $status,
                    'reference' => $reference,
                    'submitted_at' => $stamped,
                    'resolved_at' => in_array($status, [RewardReservationSubmissionStatus::Failed->value, RewardReservationSubmissionStatus::Delivered->value], true) ? $stamped : null,
                ]);
            }

            $current = (string) $existing->getAttribute('status');

            if ($current === $status) {
                if ($reference !== null && $reference !== $existing->reference) {
                    throw new InvalidArgumentException('Submission replay is bound to a different reference.');
                }

                return $existing;
            }

            $terminal = [
                RewardReservationSubmissionStatus::Delivered->value,
                RewardReservationSubmissionStatus::Failed->value,
            ];

            if (in_array($current, $terminal, true)) {
                throw new InvalidArgumentException("Reservation submission [{$reservationKey}] is terminal [{$current}]; refusing [{$status}].");
            }

            if (in_array($status, $terminal, true)) {
                $existing->forceFill([
                    'status' => $status,
                    'reference' => $reference ?? $existing->getAttribute('reference'),
                    'resolved_at' => $stamped,
                ])->save();

                return $existing->refresh();
            }

            $existing->forceFill([
                'status' => $status,
                'reference' => $reference ?? $existing->getAttribute('reference'),
            ])->save();

            return $existing->refresh();
        });
    }

    private function authorizeReservationLots(string $reservationKey, bool $lock): bool
    {
        $lotIds = RewardPointMovement::query()
            ->where('reservation_key', $reservationKey)
            ->pluck('lot_id')
            ->unique()
            ->values()
            ->all();

        if ($lotIds === []) {
            return false;
        }

        $query = RewardPointLot::query()->whereIn('id', $lotIds)->orderBy('id');
        $lots = $query->get(['id', 'program_id', 'award_id', 'owner_scope']);

        if ($lots->count() !== count($lotIds)) {
            throw new InvalidArgumentException('Reservation lot is missing.');
        }

        RewardPointLotScope::assertAccessible($lots);

        if ($lock) {
            $query->lockForUpdate()->get(['id']);
        }

        return true;
    }

    private function assertPendingPieces(string $reservationKey): void
    {
        $locked = RewardPointMovement::query()
            ->where('reservation_key', $reservationKey)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $linked = $locked
            ->filter(static fn (RewardPointMovement $movement): bool => $movement->linked_movement_id !== null)
            ->map(static fn (RewardPointMovement $movement): string => (string) $movement->linked_movement_id)
            ->all();

        $pending = $locked
            ->filter(static fn (RewardPointMovement $movement): bool => $movement->kind === RewardPointMovementKind::Reserve)
            ->reject(static fn (RewardPointMovement $movement): bool => in_array((string) $movement->getKey(), $linked, true));

        if ($pending->isEmpty()) {
            throw new InvalidArgumentException(
                "Reservation [{$reservationKey}] has no pending pieces; refusing a late handoff mark on resolved value."
            );
        }
    }
}
