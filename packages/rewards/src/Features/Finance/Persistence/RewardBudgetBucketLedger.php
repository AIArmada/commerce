<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Finance\Persistence;

use AIArmada\Rewards\Enums\RewardBudgetMovementKind;
use AIArmada\Rewards\Features\Finance\Models\RewardBudgetBucket;
use AIArmada\Rewards\Features\Finance\Models\RewardBudgetMovement;
use AIArmada\Rewards\Features\Finance\Models\RewardFundingEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Serialization and O(1) balance owner for program + currency budgets.
 *
 * The bucket row is the single writer lock for a budget. It is created
 * idempotently from the current immutable history the first time a writer
 * needs it, then advanced in the same transaction as each append. Because
 * every writer takes this lock first, balance reads never need to lock or
 * hydrate the movement history.
 */
final class RewardBudgetBucketLedger
{
    public static function lock(string $programId, string $currency): RewardBudgetBucket
    {
        $currency = RewardBudgetLedger::normalizeCurrency($currency);

        $existing = RewardBudgetBucket::query()
            ->where('program_id', $programId)
            ->where('currency', $currency)
            ->lockForUpdate()
            ->first();

        if ($existing instanceof RewardBudgetBucket) {
            return $existing;
        }

        $now = CarbonImmutable::now('UTC');

        [$funded, $reserved, $netSpent] = self::history($programId, $currency);

        RewardBudgetBucket::query()->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'program_id' => $programId,
            'currency' => $currency,
            'funded_minor' => $funded,
            'reserved_minor' => $reserved,
            'net_spent_minor' => $netSpent,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return RewardBudgetBucket::query()
            ->where('program_id', $programId)
            ->where('currency', $currency)
            ->lockForUpdate()
            ->firstOrFail();
    }

    public static function addFunding(RewardBudgetBucket $bucket, int $amountMinor): void
    {
        if ($amountMinor <= 0 || $bucket->funded_minor > PHP_INT_MAX - $amountMinor) {
            throw new InvalidArgumentException('Budget funding must be positive and within the integer range.');
        }

        if (! $bucket->forceFill([
            'funded_minor' => $bucket->funded_minor + $amountMinor,
        ])->save()) {
            throw new RuntimeException('Budget funding counter update was cancelled.');
        }
    }

    public static function applyMovement(RewardBudgetBucket $bucket, RewardBudgetMovementKind $kind, int $amountMinor): void
    {
        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('Budget movement amount must be positive.');
        }

        $reserved = $bucket->reserved_minor;
        $netSpent = $bucket->net_spent_minor;

        match ($kind) {
            RewardBudgetMovementKind::Reserve => $reserved = self::increase($reserved, $amountMinor),
            RewardBudgetMovementKind::Release => $reserved = self::decrease($reserved, $amountMinor),
            RewardBudgetMovementKind::Spend => $netSpent = self::increase($netSpent, $amountMinor),
            RewardBudgetMovementKind::Recover => $netSpent = self::decrease($netSpent, $amountMinor),
        };

        self::assertAvailableBalanceDoesNotOverflow($bucket->funded_minor, $reserved, $netSpent);

        if (! $bucket->forceFill([
            'reserved_minor' => $reserved,
            'net_spent_minor' => $netSpent,
        ])->save()) {
            throw new RuntimeException('Budget movement counter update was cancelled.');
        }
    }

    private static function assertAvailableBalanceDoesNotOverflow(int $funded, int $reserved, int $netSpent): void
    {
        $available = self::subtract($funded, $reserved);
        self::subtract($available, $netSpent);
    }

    private static function subtract(int $left, int $right): int
    {
        if (($right > 0 && $left < PHP_INT_MIN + $right)
            || ($right < 0 && $left > PHP_INT_MAX + $right)) {
            throw new InvalidArgumentException('Budget available balance would overflow.');
        }

        return $left - $right;
    }

    private static function increase(int $value, int $amount): int
    {
        if ($value > PHP_INT_MAX - $amount) {
            throw new InvalidArgumentException('Budget counter would overflow.');
        }

        return $value + $amount;
    }

    private static function decrease(int $value, int $amount): int
    {
        if ($amount > $value) {
            throw new InvalidArgumentException('Budget counter would become negative.');
        }

        return $value - $amount;
    }

    /**
     * @return array{funded: int, reserved: int, net_spent: int, available: int}
     */
    public static function snapshot(RewardBudgetBucket $bucket): array
    {
        $funded = (int) $bucket->funded_minor;
        $reserved = (int) $bucket->reserved_minor;
        $netSpent = (int) $bucket->net_spent_minor;

        return [
            'funded' => $funded,
            'reserved' => $reserved,
            'net_spent' => $netSpent,
            'available' => $funded - $reserved - $netSpent,
        ];
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private static function history(string $programId, string $currency): array
    {
        $funded = (int) RewardFundingEntry::query()
            ->where('program_id', $programId)
            ->where('currency', $currency)
            ->sum('amount_minor');

        $byKind = RewardBudgetMovement::query()
            ->where('program_id', $programId)
            ->where('currency', $currency)
            ->selectRaw('kind, COALESCE(SUM(amount_minor), 0) as total')
            ->groupBy('kind')
            ->toBase()
            ->pluck('total', 'kind');

        $reserved = (int) ($byKind[RewardBudgetMovementKind::Reserve->value] ?? 0)
            - (int) ($byKind[RewardBudgetMovementKind::Release->value] ?? 0);
        $netSpent = (int) ($byKind[RewardBudgetMovementKind::Spend->value] ?? 0)
            - (int) ($byKind[RewardBudgetMovementKind::Recover->value] ?? 0);

        return [$funded, $reserved, $netSpent];
    }
}
