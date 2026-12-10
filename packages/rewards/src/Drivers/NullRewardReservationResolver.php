<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Drivers;

use AIArmada\Rewards\Contracts\RewardReservationResolver;

final class NullRewardReservationResolver implements RewardReservationResolver
{
    public function mayVoidReservation(string $reservationKey): bool
    {
        return false;
    }
}
