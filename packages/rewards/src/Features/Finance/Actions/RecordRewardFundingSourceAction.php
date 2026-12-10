<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Finance\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Rewards\Features\Finance\Models\RewardFundingSource;
use AIArmada\Rewards\Features\Finance\Persistence\RewardBudgetLedger;
use AIArmada\Rewards\Persistence\RewardUniqueViolation;
use AIArmada\Rewards\Support\RewardLedgerEntries;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class RecordRewardFundingSourceAction
{
    use AsAction;

    /**
     * @param  array<string, mixed>|null  $evidence
     */
    public function handle(
        string $sourceRef,
        string $currency,
        int $amountMinor,
        string $actorType,
        ?string $actorId,
        string $actorRole,
        ?array $evidence = null,
        ?CarbonInterface $decidedAt = null,
    ): RewardFundingSource {
        RewardLedgerEntries::assertActor($actorType, $actorId, $actorRole);

        if (! in_array($actorRole, ['staff', 'admin'], true) || $actorType !== 'user') {
            throw new InvalidArgumentException('Funding sources require a staff/admin user identity.');
        }

        $currency = RewardBudgetLedger::normalizeCurrency($currency);

        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('Funding source amount must be a positive minor-unit amount.');
        }

        if ($sourceRef === '' || mb_strlen($sourceRef) > 191) {
            throw new InvalidArgumentException('Funding source ref must be 1..191 characters.');
        }

        $decided = $decidedAt === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::parse($decidedAt)->setTimezone('UTC');

        $connection = (new RewardFundingSource)->getConnection();

        return $connection->transaction(function () use (
            $sourceRef,
            $currency,
            $amountMinor,
            $actorType,
            $actorId,
            $actorRole,
            $evidence,
            $decided,
            $connection,
        ): RewardFundingSource {
            $existing = OwnerScopeOverride::withoutIncludeGlobal(fn (): ?RewardFundingSource => RewardFundingSource::query()
                ->where('source_ref', $sourceRef)
                ->where('currency', $currency)
                ->lockForUpdate()
                ->first());

            if ($existing instanceof RewardFundingSource) {
                $this->assertSameTerms($existing, $amountMinor);

                return $existing;
            }

            try {
                return $connection->transaction(static function () use ($sourceRef, $currency, $amountMinor, $evidence, $actorType, $actorId, $actorRole, $decided): RewardFundingSource {
                    $record = new RewardFundingSource([
                        'source_ref' => $sourceRef,
                        'currency' => $currency,
                        'amount_minor' => $amountMinor,
                        'evidence' => $evidence,
                        'funded_by_type' => $actorType,
                        'funded_by_id' => $actorId,
                        'funded_by_role' => $actorRole,
                        'funded_at' => $decided,
                    ]);

                    if (! $record->save()) {
                        throw new RuntimeException('Funding source creation was cancelled.');
                    }

                    return $record;
                }, 1);
            } catch (QueryException $exception) {
                if (! RewardUniqueViolation::matches($exception)) {
                    throw $exception;
                }

                $winner = OwnerScopeOverride::withoutIncludeGlobal(fn (): ?RewardFundingSource => RewardFundingSource::query()
                    ->where('source_ref', $sourceRef)
                    ->where('currency', $currency)
                    ->lockForUpdate()
                    ->first());

                if (! $winner instanceof RewardFundingSource) {
                    throw $exception;
                }

                $this->assertSameTerms($winner, $amountMinor);

                return $winner;
            }
        });
    }

    private function assertSameTerms(RewardFundingSource $source, int $amountMinor): void
    {
        if ((int) $source->amount_minor !== $amountMinor) {
            throw new InvalidArgumentException('Funding source is already confirmed with a different total; record a correcting source instead.');
        }
    }
}
