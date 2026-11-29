<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Support;

use Illuminate\Database\QueryException;

/**
 * Cross-driver retry classification for deadlock victims and serialization
 * failures. PostgreSQL uses 40P01/40001; MySQL reports 40001 with driver
 * error 1213; SQLite has no deadlock class but may surface a serialization
 * message. Retries belong outside the failed transaction on every driver.
 */
final class RewardDeadlock
{
    public static function matches(QueryException $exception): bool
    {
        $code = (string) $exception->getCode();
        $errorInfo = is_array($exception->errorInfo) ? $exception->errorInfo : [];
        $message = mb_strtolower($exception->getMessage());

        if (in_array($code, ['40001', '40P01', '1213'], true)) {
            return true;
        }

        if ((int) ($errorInfo[1] ?? 0) === 1213) {
            return true;
        }

        return str_contains($message, 'deadlock')
            || str_contains($message, 'could not serialize access')
            || str_contains($message, 'serialization failure');
    }
}
