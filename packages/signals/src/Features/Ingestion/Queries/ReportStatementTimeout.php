<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

final class ReportStatementTimeout
{
    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function run(ConnectionInterface $connection, Closure $callback): mixed
    {
        $timeout = (int) config('signals.reporting.statement_timeout_ms', 15000);

        if ($timeout <= 0 || $connection->transactionLevel() > 0 || ($connection instanceof Connection && $connection->getPdo()->inTransaction())) {
            return $callback();
        }

        return $connection->transaction(static function () use ($connection, $timeout, $callback): mixed {
            $connection->statement('SET LOCAL statement_timeout = ' . $timeout);

            return $callback();
        });
    }
}
