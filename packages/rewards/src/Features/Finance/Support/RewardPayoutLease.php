<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Finance\Support;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Durable lease window for a provider call that runs outside a database
 * transaction. Callers persist the deadline before the adapter call; a
 * recovering action may claim the same row only after the lease expires.
 */
final readonly class RewardPayoutLease
{
    public const int DEFAULT_SECONDS = 300;

    public static function seconds(): int
    {
        $configured = config('rewards.payouts.operation_lease_seconds', self::DEFAULT_SECONDS);

        return is_int($configured) && $configured > 0 ? $configured : self::DEFAULT_SECONDS;
    }

    public static function expiresAt(CarbonImmutable $started): CarbonImmutable
    {
        return $started->addSeconds(self::seconds());
    }

    /**
     * @param  array<string, mixed>|null  $evidence
     */
    public static function isActive(?array $evidence, string $key, ?CarbonImmutable $now = null): bool
    {
        $expires = data_get($evidence, $key);

        if (! is_string($expires) || $expires === '') {
            return false;
        }

        try {
            return CarbonImmutable::parse($expires)->greaterThan($now ?? CarbonImmutable::now('UTC'));
        } catch (Throwable) {
            return false;
        }
    }
}
