<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Drivers;

use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardSourceFact;

final class NullRewardSourceFactReader implements RewardSourceFactReader
{
    public function read(string $sourceBusinessKey): ?RewardSourceFact
    {
        return null;
    }

    public function readMany(array $sourceBusinessKeys): array
    {
        $facts = [];

        foreach ($sourceBusinessKeys as $sourceBusinessKey) {
            $facts[(string) $sourceBusinessKey] = null;
        }

        return $facts;
    }
}
