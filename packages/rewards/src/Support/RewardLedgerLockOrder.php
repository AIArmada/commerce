<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Support;

final class RewardLedgerLockOrder
{
    /**
     * @param  list<string>  $keys
     * @return list<string>
     */
    public static function sorted(array $keys): array
    {
        $sorted = array_values(array_unique($keys));
        sort($sorted);

        return $sorted;
    }
}
