<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Persistence;

use Illuminate\Database\QueryException;

final readonly class RewardUniqueViolation
{
    public static function matches(QueryException $exception): bool
    {
        return (string) ($exception->errorInfo[0] ?? $exception->getCode()) === '23505';
    }
}
