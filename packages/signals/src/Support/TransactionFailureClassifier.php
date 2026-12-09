<?php

declare(strict_types=1);

namespace AIArmada\Signals\Support;

use AIArmada\Signals\Exceptions\CommerceSignalTransactionControlFailed;
use Illuminate\Container\Container;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector as ConcurrencyErrorDetectorContract;
use Illuminate\Contracts\Database\LostConnectionDetector as LostConnectionDetectorContract;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\LostConnectionDetector;
use Throwable;

final class TransactionFailureClassifier
{
    public static function causedByConcurrencyError(Throwable $e): bool
    {
        return self::concurrencyDetector()->causedByConcurrencyError($e);
    }

    public static function causedByLostConnection(Throwable $e): bool
    {
        return self::lostConnectionDetector()->causedByLostConnection($e);
    }

    public static function unwrapForHostRetry(DeadlockException $e): Throwable
    {
        if (self::causedByConcurrencyError($e)) {
            return $e;
        }

        $recognized = null;
        $candidate = $e->getPrevious();

        while ($candidate !== null) {
            if (self::causedByConcurrencyError($candidate)) {
                $recognized = $candidate;
            }

            $candidate = $candidate->getPrevious();
        }

        return $recognized ?? $e;
    }

    public static function unwrapMarkerForHostRetry(CommerceSignalTransactionControlFailed $e): Throwable
    {
        $cause = $e->getPrevious();

        if ($cause instanceof DeadlockException) {
            return self::unwrapForHostRetry($cause);
        }

        if ($cause !== null && self::causedByConcurrencyError($cause)) {
            return $cause;
        }

        return $e;
    }

    private static function concurrencyDetector(): ConcurrencyErrorDetectorContract
    {
        $container = Container::getInstance();

        $detector = $container->bound(ConcurrencyErrorDetectorContract::class)
            ? $container->make(ConcurrencyErrorDetectorContract::class)
            : new ConcurrencyErrorDetector;

        return $detector instanceof ConcurrencyErrorDetectorContract
            ? $detector
            : new ConcurrencyErrorDetector;
    }

    private static function lostConnectionDetector(): LostConnectionDetectorContract
    {
        $container = Container::getInstance();

        $detector = $container->bound(LostConnectionDetectorContract::class)
            ? $container->make(LostConnectionDetectorContract::class)
            : new LostConnectionDetector;

        return $detector instanceof LostConnectionDetectorContract
            ? $detector
            : new LostConnectionDetector;
    }
}
