<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Finance\Actions;

use AIArmada\Rewards\Enums\RewardBudgetMovementKind;
use AIArmada\Rewards\Features\Finance\Models\RewardBudgetBucket;
use AIArmada\Rewards\Features\Finance\Models\RewardBudgetMovement;
use AIArmada\Rewards\Features\Finance\Models\RewardFundingEntry;
use AIArmada\Rewards\Features\Finance\Persistence\RewardBudgetBucketLedger;
use AIArmada\Rewards\Persistence\RewardUniqueViolation;
use AIArmada\Rewards\Support\RewardLedgerEntries;
use AIArmada\Rewards\Support\RewardRuleValidator;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use RuntimeException;

final readonly class RewardBudgetLedger
{
    public static function connection(): ConnectionInterface
    {
        $connection = (new RewardBudgetBucket)->getConnection();

        if ((new RewardFundingEntry)->getConnection() !== $connection || (new RewardBudgetMovement)->getConnection() !== $connection) {
            throw new RuntimeException('Reward budget requires a shared database connection.');
        }

        return $connection;
    }

    /**
     * @return array{funded: int, reserved: int, net_spent: int, available: int}
     */
    public static function balances(string $programId, string $currency): array
    {
        self::connection();
        $currency = self::normalizeCurrency($currency);

        $funding = RewardFundingEntry::query()
            ->where('program_id', $programId)
            ->where('currency', $currency)
            ->selectRaw("'funded' as kind, COALESCE(SUM(amount_minor), 0) as total");

        $movements = RewardBudgetMovement::query()
            ->where('program_id', $programId)
            ->where('currency', $currency)
            ->selectRaw('kind, COALESCE(SUM(amount_minor), 0) as total')
            ->groupBy('kind');

        $byKind = $funding->unionAll($movements)->pluck('total', 'kind');
        $funded = (int) ($byKind['funded'] ?? 0);

        $reserve = (int) ($byKind[RewardBudgetMovementKind::Reserve->value] ?? 0);
        $release = (int) ($byKind[RewardBudgetMovementKind::Release->value] ?? 0);
        $spend = (int) ($byKind[RewardBudgetMovementKind::Spend->value] ?? 0);
        $recover = (int) ($byKind[RewardBudgetMovementKind::Recover->value] ?? 0);

        $reserved = $reserve - $release;
        $netSpent = $spend - $recover;

        return [
            'funded' => $funded,
            'reserved' => $reserved,
            'net_spent' => $netSpent,
            'available' => $funded - $reserved - $netSpent,
        ];
    }

    public static function assertInvariant(string $programId, string $currency): void
    {
        $balances = self::balances($programId, $currency);

        if ($balances['reserved'] < 0 || $balances['net_spent'] < 0 || $balances['available'] < 0
            || $balances['funded'] !== $balances['available'] + $balances['reserved'] + $balances['net_spent']
        ) {
            throw new InvalidArgumentException('Reward budget invariant violated; refusing further movement.');
        }
    }

    public static function releaseKeyForAttempt(string $awardId, int $attempt, string $reason): string
    {
        return "release:{$awardId}:attempt:" . max(1, $attempt) . ":{$reason}";
    }

    /**
     * Current reservation attempt from request evidence (1 when the
     * request never requeued).
     *
     * @param  array<string, mixed>|null  $evidence
     */
    public static function attemptOf(?array $evidence): int
    {
        return max(1, (int) ($evidence['attempt'] ?? 1));
    }

    public static function obligateKey(string $awardId, int $epoch): string
    {
        return "obligate:{$awardId}:e" . max(0, $epoch);
    }

    public static function releaseObligateKey(string $awardId, int $epoch): string
    {
        return 'release:' . self::obligateKey($awardId, $epoch);
    }

    public static function normalizeCurrency(string $currency): string
    {
        $currency = mb_strtoupper(mb_trim($currency));

        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new InvalidArgumentException('Budget currency must be an explicit 3-letter ISO-4217 code.');
        }

        if (! in_array($currency, RewardRuleValidator::currencies(), true)) {
            throw new InvalidArgumentException('Budget currency [' . $currency . '] is not allowlisted in rewards.currencies.');
        }

        return $currency;
    }

    public static function lockFunding(string $programId, string $currency): int
    {
        $bucket = RewardBudgetBucketLedger::lock($programId, $currency);

        return (int) $bucket->funded_minor;
    }

    /**
     * Read the balance legs from the locked bucket. Every writer holds the
     * bucket first, so the counters are the authoritative current state and
     * movement history is never gathered into PHP memory.
     *
     * @return array{funded: int, reserved: int, net_spent: int, available: int}
     */
    public static function lockedBalances(string $programId, string $currency): array
    {
        return RewardBudgetBucketLedger::snapshot(
            RewardBudgetBucketLedger::lock($programId, $currency)
        );
    }

    /**
     * Terminal sanity: funded, reserved, and net spent can never go
     * negative. Available MAY go negative for an underfunded program
     * (earned obligations exceed confirmed funding — truthful, and the
     * approval gate refuses until funding lands), but the legs never do:
     * a negative leg means a release without its reserve.
     *
     * @param  array{funded: int, reserved: int, net_spent: int, available: int}  $balances
     */
    public static function assertNonNegativeLegs(array $balances): void
    {
        foreach (['funded', 'reserved', 'net_spent'] as $leg) {
            if (($balances[$leg] ?? 0) < 0) {
                throw new InvalidArgumentException("Budget invariant violated: [{$leg}] went negative.");
            }
        }
    }

    public static function append(
        RewardBudgetMovementKind $kind,
        string $movementKey,
        string $programId,
        string $currency,
        int $amountMinor,
        ?string $awardId,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        CarbonImmutable $decided,
    ): RewardBudgetMovement {
        if ($movementKey === '' || mb_strlen($movementKey) > 191) {
            throw new InvalidArgumentException('Budget movement key must be 1..191 characters.');
        }

        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('Budget movement amount must be a positive minor-unit amount.');
        }

        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);

        $connection = self::connection();

        return $connection->transaction(static function () use ($connection, $kind, $movementKey, $programId, $currency, $amountMinor, $awardId, $actorType, $actorId, $actorRole, $decided): RewardBudgetMovement {
            $bucket = RewardBudgetBucketLedger::lock($programId, self::normalizeCurrency($currency));

            try {
                $movement = $connection->transaction(static function () use ($movementKey, $programId, $currency, $kind, $awardId, $amountMinor, $actorType, $actorId, $actorRole, $decided): RewardBudgetMovement {
                    $record = new RewardBudgetMovement([
                        'movement_key' => $movementKey,
                        'program_id' => $programId,
                        'currency' => self::normalizeCurrency($currency),
                        'kind' => $kind,
                        'award_id' => $awardId,
                        'amount_minor' => $amountMinor,
                        'actor_type' => $actorType,
                        'actor_id' => $actorId,
                        'actor_role' => $actorRole,
                        'decided_at' => $decided,
                    ]);

                    if (! $record->save()) {
                        throw new RuntimeException('Budget movement creation was cancelled.');
                    }

                    return $record;
                }, 1);
            } catch (QueryException $exception) {
                if (! RewardUniqueViolation::matches($exception)) {
                    throw $exception;
                }

                $existing = RewardBudgetMovement::query()
                    ->where('movement_key', $movementKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing instanceof RewardBudgetMovement
                    && $existing->kind === $kind
                    && (string) $existing->program_id === $programId
                    && mb_strtoupper((string) $existing->currency) === self::normalizeCurrency($currency)
                    && (int) $existing->amount_minor === $amountMinor
                    && (string) ($existing->award_id ?? '') === (string) ($awardId ?? '')
                ) {
                    return $existing;
                }

                throw new InvalidArgumentException('Budget movement key is already bound to different terms; supply a fresh key.', 0, $exception);
            }

            RewardBudgetBucketLedger::applyMovement($bucket, $kind, $amountMinor);

            return $movement;
        });
    }
}
