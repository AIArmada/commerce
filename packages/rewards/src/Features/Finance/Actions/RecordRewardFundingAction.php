<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Finance\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Rewards\Features\Finance\Models\RewardFundingEntry;
use AIArmada\Rewards\Features\Finance\Models\RewardFundingSource;
use AIArmada\Rewards\Features\Finance\Persistence\RewardBudgetBucketLedger;
use AIArmada\Rewards\Features\Finance\Persistence\RewardBudgetLedger;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use AIArmada\Rewards\Persistence\RewardUniqueViolation;
use AIArmada\Rewards\Support\RewardLedgerEntries;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * Allocate confirmed funding from a global source to one program +
 * currency (operator setup input).
 *
 * The source row carries the confirmed total; this action draws a bounded
 * allocation from it. Concurrent allocations serialize on the source
 * row, so one deposit split across programs can never overallocate, and
 * no currency is ever summed or converted. Entries are immutable; a
 * correction is a new entry, never a rewrite. This action never moves
 * live money and never activates a program.
 */
final readonly class RecordRewardFundingAction
{
    public function __construct(
        private RewardProgramLockApi $programs,
    ) {}

    use AsAction;

    /**
     * @param  array<string, mixed>|null  $evidence
     */
    public function handle(
        string $programId,
        string $currency,
        int $amountMinor,
        string $sourceRef,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        ?array $evidence = null,
        ?CarbonInterface $decidedAt = null,
    ): RewardFundingEntry {
        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);

        if (! in_array($actorRole, ['staff', 'admin'], true) || $actorType !== 'user') {
            throw new InvalidArgumentException('Funding entries require a staff/admin user identity.');
        }

        $currency = RewardBudgetLedger::normalizeCurrency($currency);

        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('Funding amount must be a positive minor-unit amount.');
        }

        if ($sourceRef === '' || mb_strlen($sourceRef) > 191) {
            throw new InvalidArgumentException('Funding source ref must be 1..191 characters.');
        }

        $decided = $decidedAt === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::parse($decidedAt)->setTimezone('UTC');

        $connection = RewardBudgetLedger::connection();

        if ((new RewardFundingSource)->getConnection() !== $connection || $this->programs->accessibleProgramIds()->getConnection() !== $connection) {
            throw new RuntimeException('Reward funding requires a shared database connection.');
        }

        return $connection->transaction(function () use (
            $programId,
            $currency,
            $amountMinor,
            $sourceRef,
            $actorType,
            $actorId,
            $actorRole,
            $evidence,
            $decided,
            $connection,
        ): RewardFundingEntry {
            $this->programs->lockScopedProgram($programId);

            $source = OwnerScopeOverride::withoutIncludeGlobal(fn (): ?RewardFundingSource => RewardFundingSource::query()
                ->where('source_ref', $sourceRef)
                ->where('currency', $currency)
                ->lockForUpdate()
                ->first());

            if (! $source instanceof RewardFundingSource) {
                throw new InvalidArgumentException('Unknown confirmed funding source; record the source before allocating from it.');
            }

            $replay = RewardFundingEntry::query()
                ->where('program_id', $programId)
                ->where('source_ref', $sourceRef)
                ->lockForUpdate()
                ->first();

            if ($replay instanceof RewardFundingEntry) {
                if (mb_strtoupper((string) $replay->currency) === $currency
                    && (int) $replay->amount_minor === $amountMinor
                    && (string) $replay->source_id === (string) $source->getKey()
                ) {
                    return $replay;
                }

                throw new InvalidArgumentException('Funding allocation ref is already bound to different terms; supply a fresh ref.');
            }

            $allocated = (int) RewardFundingEntry::query()
                ->where('source_id', $source->getKey())
                ->sum('amount_minor');

            if ($allocated > $source->amount_minor || $amountMinor > $source->amount_minor - $allocated) {
                throw new InvalidArgumentException('Funding source cannot cover this allocation; refusing overallocation.');
            }

            $bucket = RewardBudgetBucketLedger::lock($programId, $currency);

            try {
                // Savepoint-scoped: a unique violation rolls back to the
                // savepoint so the replay re-read below still runs on
                // PostgreSQL (a bare failed insert would abort the txn).
                $entry = $connection->transaction(static function () use ($programId, $currency, $amountMinor, $sourceRef, $source, $evidence, $actorType, $actorId, $actorRole, $decided): RewardFundingEntry {
                    $record = new RewardFundingEntry([
                        'program_id' => $programId,
                        'currency' => $currency,
                        'amount_minor' => $amountMinor,
                        'source_ref' => $sourceRef,
                        'source_id' => $source->getKey(),
                        'evidence' => $evidence,
                        'funded_by_type' => $actorType,
                        'funded_by_id' => $actorId,
                        'funded_by_role' => $actorRole,
                        'funded_at' => $decided,
                    ]);

                    if (! $record->save()) {
                        throw new RuntimeException('Funding allocation creation was cancelled.');
                    }

                    return $record;
                }, 1);

                RewardBudgetBucketLedger::addFunding($bucket, $amountMinor);

                return $entry;
            } catch (QueryException $exception) {
                if (! RewardUniqueViolation::matches($exception)) {
                    throw $exception;
                }

                $winner = RewardFundingEntry::query()
                    ->where('program_id', $programId)
                    ->where('source_ref', $sourceRef)
                    ->lockForUpdate()
                    ->first();

                if ($winner instanceof RewardFundingEntry
                    && mb_strtoupper((string) $winner->currency) === $currency
                    && (int) $winner->amount_minor === $amountMinor
                    && (string) $winner->source_id === (string) $source->getKey()
                ) {
                    return $winner;
                }

                throw new InvalidArgumentException(
                    'Funding allocation ref is already bound to different terms; supply a fresh ref.',
                    0,
                    $exception,
                );
            }
        });
    }
}
