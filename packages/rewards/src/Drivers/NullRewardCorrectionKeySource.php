<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Drivers;

use AIArmada\Rewards\Contracts\RewardCorrectionKeySource;

final class NullRewardCorrectionKeySource implements RewardCorrectionKeySource
{
    public function taintedKeys(int $limit): array
    {
        return [];
    }

    public function causeFor(string $businessKey): ?array
    {
        return null;
    }
}
