<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Points\Queries;

use AIArmada\Rewards\Contracts\RewardReservationResolver;
use AIArmada\Rewards\Data\RewardReservationSubmissionStatus;
use AIArmada\Rewards\Features\Points\Models\RewardPointReservationSubmission;

final class PointLedgerRewardReservationResolver implements RewardReservationResolver
{
    public function mayVoidReservation(string $reservationKey): bool
    {
        if ($reservationKey === '' || mb_strlen($reservationKey) > 191) {
            return false;
        }

        $submission = RewardPointReservationSubmission::query()
            ->where('reservation_key', $reservationKey)
            ->lockForUpdate()
            ->first();

        if (! $submission instanceof RewardPointReservationSubmission) {
            return true;
        }

        return (string) $submission->getAttribute('status') === RewardReservationSubmissionStatus::Failed->value
            && $submission->getAttribute('resolved_at') !== null;
    }
}
