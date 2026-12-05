<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Support;

use Illuminate\Database\QueryException;

final class RewardDeadlock
{
    public static function matches(QueryException $exception): bool
    {
        return in_array((string) ($exception->errorInfo[0] ?? $exception->getCode()), ['40001', '40P01'], true);
    }
}
