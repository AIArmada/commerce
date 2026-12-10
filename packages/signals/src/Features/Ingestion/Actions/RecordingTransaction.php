<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\Signals\Exceptions\CommerceSignalTransactionControlFailed;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

final readonly class RecordingTransaction
{
    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function run(callable $callback, int $attempts = 1): mixed
    {
        if ($attempts < 1) {
            throw new InvalidArgumentException('Transaction attempts must be positive.');
        }

        /** @var Throwable|null $callbackFailure */
        $callbackFailure = null;

        try {
            return DB::transaction(function () use ($callback, &$callbackFailure): mixed {
                try {
                    return $callback();
                } catch (Throwable $e) {
                    $callbackFailure = $e;

                    throw $e;
                }
            }, $attempts);
        } catch (Throwable $e) {
            throw self::classifyEscaped($e, $callbackFailure);
        }
    }

    public static function classifyEscaped(Throwable $escaped, ?Throwable $callbackFailure): Throwable
    {
        if ($escaped instanceof DeadlockException) {
            return $escaped;
        }

        if ($callbackFailure !== null && $escaped === $callbackFailure) {
            return $escaped;
        }

        return CommerceSignalTransactionControlFailed::fromControlFailure($escaped, $callbackFailure);
    }
}
