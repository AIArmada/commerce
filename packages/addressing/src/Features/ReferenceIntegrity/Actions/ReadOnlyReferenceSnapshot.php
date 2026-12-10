<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\ReferenceIntegrity\Actions;

use Illuminate\Database\Connection;
use InvalidArgumentException;

final readonly class ReadOnlyReferenceSnapshot
{
    /**
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    public static function run(Connection $connection, callable $read): mixed
    {
        if ($connection->transactionLevel() > 0) {
            throw new InvalidArgumentException('PostgreSQL reference exports cannot run inside an existing transaction because the snapshot boundary must be established before any queries.');
        }

        return $connection->transaction(static function () use ($connection, $read): mixed {
            $connection->select('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY', [], false);

            return $read();
        });
    }
}
