<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Conversions\Api\BudgetCommitmentGuard;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBudgetCommitment;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Support\RevenueVolume;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use LogicException;

final readonly class CommitConversionBudget implements BudgetCommitmentGuard
{
    private const array EFFECTIVE_ADJUSTMENT_STATUSES = ['pending', 'qualified', 'approved', 'paid'];

    public function commitForConversion(
        ?string $programId,
        string $affiliateId,
        ?string $campaignKey,
        string $currency,
        int $amountMinor,
        CarbonImmutable $occurredAt,
        array $budgetTerms,
        ?string $policyVersionId = null,
        ?CarbonImmutable $policyEffectiveFrom = null,
        ?int $policyVersionNumber = null,
    ): array {
        $conversionCurrency = $this->normalizeCurrency($currency);

        if ($budgetTerms === []) {
            return $this->noCommit($conversionCurrency);
        }

        $budgetCurrency = array_key_exists('currency', $budgetTerms)
            ? $this->normalizeCurrency((string) $budgetTerms['currency'])
            : $conversionCurrency;
        $requestedMinor = max(0, $amountMinor);

        if ($requestedMinor > 0 && $budgetCurrency !== $conversionCurrency) {
            $requestedMinor = max(0, RevenueVolume::convert($requestedMinor, $conversionCurrency, $budgetCurrency, $occurredAt));
        }

        $periodType = (string) ($budgetTerms['period'] ?? 'monthly');
        $period = $this->periodFor($occurredAt, $periodType);
        $scopes = $this->scopes($programId, $affiliateId, $campaignKey, $budgetTerms);
        $hasCountCeiling = false;

        foreach ($scopes as $scope) {
            if ($scope['count_ceiling'] !== null) {
                $hasCountCeiling = true;

                break;
            }
        }

        if ($requestedMinor <= 0 && ! $hasCountCeiling) {
            return $this->noCommit($budgetCurrency);
        }

        $connection = (new AffiliateBudgetCommitment)->getConnection();

        return $connection->transaction(function () use ($scopes, $budgetCurrency, $period, $periodType, $requestedMinor, $policyVersionId, $policyEffectiveFrom, $policyVersionNumber): array {
            $rows = [];

            foreach ($scopes as $scope) {
                $rows[] = $this->lockScopeRow(
                    $scope,
                    $budgetCurrency,
                    $period,
                    $periodType,
                    $policyVersionId,
                    $policyEffectiveFrom,
                    $policyVersionNumber,
                );
            }

            $primary = $rows[0] ?? null;

            if (! $primary instanceof AffiliateBudgetCommitment) {
                throw new LogicException('Budget commitment scopes are unavailable.');
            }

            $exhausted = false;

            foreach ($rows as $row) {
                $remaining = $row->remainingMinor();

                if ($remaining !== null && $remaining < $requestedMinor) {
                    $exhausted = true;
                }

                $remainingCount = $row->remainingCount();

                if ($remainingCount !== null && $remainingCount < 1) {
                    $exhausted = true;
                }
            }

            if ($exhausted) {
                return [
                    'commitment_id' => (string) $primary->getKey(),
                    'committed_minor' => 0,
                    'committed_count' => 0,
                    'exhausted' => true,
                    'currency' => $budgetCurrency,
                    'requested_minor' => $requestedMinor,
                    'shortfall_minor' => $requestedMinor,
                ];
            }

            foreach ($rows as $row) {
                $row->forceFill([
                    'committed_minor' => (int) $row->committed_minor + $requestedMinor,
                    'committed_count' => (int) $row->committed_count + 1,
                ])->save();
            }

            return [
                'commitment_id' => (string) $primary->getKey(),
                'committed_minor' => $requestedMinor,
                'committed_count' => 1,
                'exhausted' => false,
                'currency' => $budgetCurrency,
                'requested_minor' => $requestedMinor,
                'shortfall_minor' => 0,
            ];
        }, attempts: 3);
    }

    public function releaseForConversion(string $conversionId, ?int $amountMinor = null): void
    {
        $connection = (new AffiliateConversion)->getConnection();

        $connection->transaction(function () use ($conversionId, $amountMinor): void {
            $conversion = AffiliateConversion::forOwner()->whereKey($conversionId)->lockForUpdate()->first();

            if ($conversion === null || $conversion->budget_commitment_id === null) {
                return;
            }

            $committedMinor = max(0, (int) $conversion->budget_committed_minor);
            $committedCount = max(0, (int) ($conversion->budget_committed_count ?? 0));

            if ($committedCount === 0 && $committedMinor > 0) {
                $committedCount = 1;
            }

            if ($committedMinor <= 0 && $committedCount <= 0) {
                if ($amountMinor === null) {
                    $this->clearUncoveredEvidence($conversion);
                }

                return;
            }

            $release = $amountMinor === null
                ? $committedMinor
                : min(max(0, $amountMinor), $committedMinor);
            $fullRelease = $amountMinor === null || $amountMinor >= $committedMinor;

            if (! $fullRelease && $release <= 0) {
                return;
            }

            $this->applyRelease($conversion, $release, $fullRelease, $committedMinor, $committedCount);
        }, attempts: 3);
    }

    public function syncAdjustmentRelease(string $conversionId, bool $forceFullRelease = false): void
    {
        $connection = (new AffiliateConversion)->getConnection();

        $connection->transaction(function () use ($conversionId, $forceFullRelease): void {
            $conversion = AffiliateConversion::forOwner()->whereKey($conversionId)->lockForUpdate()->first();

            if ($conversion === null || $conversion->budget_commitment_id === null) {
                return;
            }

            $committedMinor = max(0, (int) $conversion->budget_committed_minor);
            $reservedMinor = max(0, (int) $conversion->budget_reserved_minor, $committedMinor);
            $committedCount = max(0, (int) $conversion->budget_committed_count);
            $storedReservedCount = max(0, (int) $conversion->budget_reserved_count);
            $reservedCount = $storedReservedCount > 0
                ? $storedReservedCount
                : (($reservedMinor > 0 || $committedMinor > 0 || $committedCount > 0) ? 1 : 0);

            if ($reservedMinor <= 0 && $reservedCount <= 0) {
                return;
            }

            $originalCommission = max(0, (int) $conversion->commission_minor);
            $originalValue = max(0, (int) $conversion->value_minor);
            $adjustments = AffiliateConversion::query()
                ->withoutOwnerScope()
                ->where('parent_conversion_id', $conversion->getKey())
                ->where('conversion_type', 'adjustment')
                ->whereIn('status', self::EFFECTIVE_ADJUSTMENT_STATUSES)
                ->whereRaw('UPPER(commission_currency) = ?', [mb_strtoupper((string) $conversion->commission_currency)]);

            if ($conversion->owner_type === null || $conversion->owner_id === null) {
                $adjustments->whereNull('owner_type')->whereNull('owner_id');
            } else {
                $adjustments->where('owner_type', $conversion->owner_type)
                    ->where('owner_id', (string) $conversion->owner_id);
            }

            $adjustments = $adjustments
                ->whereRaw('payer_reference IS NOT DISTINCT FROM ?', [$conversion->payer_reference])
                ->get(['commission_minor', 'value_minor']);
            $adjustmentCommission = 0;
            $adjustmentValue = 0;

            foreach ($adjustments as $adjustment) {
                $adjustmentCommission += (int) $adjustment->commission_minor;
                $adjustmentValue += (int) $adjustment->value_minor;
            }

            $reversedCommission = min($originalCommission, max(0, -$adjustmentCommission));
            $reversedValue = min($originalValue, max(0, -$adjustmentValue));
            $fullByCommission = $originalCommission > 0 && $reversedCommission >= $originalCommission;
            $fullByValue = $originalCommission === 0 && (
                ($originalValue > 0 && $reversedValue >= $originalValue)
                || ($originalValue === 0 && $forceFullRelease && $adjustmentValue <= 0)
            );
            $fullRelease = $fullByCommission || $fullByValue;

            if ($fullRelease) {
                $desiredMinor = 0;
                $desiredCount = 0;
            } else {
                $targetRelease = $originalCommission <= 0
                    ? 0
                    : $this->proportionalRelease($reservedMinor, $reversedCommission, $originalCommission);
                $desiredMinor = max(0, min($reservedMinor, $reservedMinor - $targetRelease));
                $desiredCount = $reservedCount;
            }

            $minorDelta = $desiredMinor - $committedMinor;
            $countDelta = $desiredCount - $committedCount;
            ['rows' => $rows, 'currency' => $budgetCurrency] = $this->lockCommitmentRows($conversion);

            if ($minorDelta > 0 || $countDelta > 0) {
                $canCommit = $rows !== [];

                foreach ($rows as $row) {
                    if ($minorDelta > 0) {
                        $availableMinor = $row->ceiling_minor === null
                            ? PHP_INT_MAX
                            : (int) $row->ceiling_minor - ((int) $row->committed_minor - (int) $row->released_minor);

                        if ((int) $row->released_minor < $minorDelta || $availableMinor < $minorDelta) {
                            $canCommit = false;
                        }
                    }

                    if ($countDelta > 0) {
                        $availableCount = $row->count_ceiling === null
                            ? PHP_INT_MAX
                            : (int) $row->count_ceiling - (int) $row->committed_count;

                        if ($availableCount < $countDelta) {
                            $canCommit = false;
                        }
                    }
                }

                if (! $canCommit) {
                    if ($minorDelta > 0) {
                        $minorDelta = 0;
                    }

                    if ($countDelta > 0) {
                        $countDelta = 0;
                    }
                }
            }

            $actualMinor = $committedMinor + $minorDelta;
            $actualCount = $committedCount + $countDelta;

            if ($minorDelta !== 0 || $countDelta !== 0) {
                foreach ($rows as $row) {
                    $attributes = [];

                    if ($minorDelta > 0) {
                        $attributes['released_minor'] = (int) $row->released_minor - $minorDelta;
                    } elseif ($minorDelta < 0) {
                        $attributes['released_minor'] = min((int) $row->released_minor + abs($minorDelta), (int) $row->committed_minor);
                    }

                    if ($countDelta > 0) {
                        $attributes['committed_count'] = (int) $row->committed_count + $countDelta;
                    } elseif ($countDelta < 0) {
                        $attributes['committed_count'] = max(0, (int) $row->committed_count - abs($countDelta));
                    }

                    $row->forceFill($attributes)->save();
                }
            }

            $metadata = is_array($conversion->metadata) ? $conversion->metadata : [];
            $uncoveredMinor = max(0, $desiredMinor - $actualMinor);
            $uncoveredCount = max(0, $desiredCount - $actualCount);
            $metadataChanged = false;

            if ($uncoveredMinor > 0 || $uncoveredCount > 0) {
                $uncovered = [
                    'budget_uncovered_currency' => $budgetCurrency,
                    'budget_uncovered_minor' => $uncoveredMinor,
                    'budget_uncovered_count' => $uncoveredCount,
                ];

                foreach ($uncovered as $key => $value) {
                    if (($metadata[$key] ?? null) !== $value) {
                        $metadata[$key] = $value;
                        $metadataChanged = true;
                    }
                }
            } else {
                foreach (['budget_uncovered_currency', 'budget_uncovered_minor', 'budget_uncovered_count'] as $key) {
                    if (array_key_exists($key, $metadata)) {
                        unset($metadata[$key]);
                        $metadataChanged = true;
                    }
                }
            }

            $conversionAttributes = [];

            if ($actualMinor !== $committedMinor) {
                $conversionAttributes['budget_committed_minor'] = $actualMinor;
            }

            if ($actualCount !== $committedCount) {
                $conversionAttributes['budget_committed_count'] = $actualCount;
            }

            if ($metadataChanged) {
                $conversionAttributes['metadata'] = $metadata;
            }

            if ($conversionAttributes !== []) {
                $conversion->forceFill($conversionAttributes)->save();
            }
        }, attempts: 3);
    }

    private function applyRelease(
        AffiliateConversion $conversion,
        int $release,
        bool $fullRelease,
        int $committedMinor,
        int $committedCount,
    ): void {
        ['rows' => $scopeRows] = $this->lockCommitmentRows($conversion);

        foreach ($scopeRows as $row) {
            $attributes = [
                'released_minor' => min((int) $row->released_minor + $release, (int) $row->committed_minor),
            ];

            if ($fullRelease) {
                $attributes['committed_count'] = max(0, (int) $row->committed_count - $committedCount);
            }

            $row->forceFill($attributes)->save();
        }

        $conversionAttributes = [
            'budget_committed_minor' => max(0, $committedMinor - $release),
        ];

        if ($fullRelease) {
            $conversionAttributes['budget_committed_count'] = 0;
            $metadata = is_array($conversion->metadata) ? $conversion->metadata : [];

            foreach (['budget_uncovered_currency', 'budget_uncovered_minor', 'budget_uncovered_count'] as $key) {
                unset($metadata[$key]);
            }

            $conversionAttributes['metadata'] = $metadata;
        }

        $conversion->forceFill($conversionAttributes)->save();
    }

    private function clearUncoveredEvidence(AffiliateConversion $conversion): void
    {
        $metadata = is_array($conversion->metadata) ? $conversion->metadata : [];
        $changed = false;

        foreach (['budget_uncovered_currency', 'budget_uncovered_minor', 'budget_uncovered_count'] as $key) {
            if (array_key_exists($key, $metadata)) {
                unset($metadata[$key]);
                $changed = true;
            }
        }

        if ($changed) {
            $conversion->forceFill(['metadata' => $metadata])->save();
        }
    }

    /** @return array{rows: list<AffiliateBudgetCommitment>, currency: string} */
    private function lockCommitmentRows(AffiliateConversion $conversion): array
    {
        $occurredAt = $conversion->occurred_at !== null
            ? CarbonImmutable::instance($conversion->occurred_at)
            : CarbonImmutable::now();
        $campaignKey = is_string($conversion->metadata['campaign_key'] ?? null) ? $conversion->metadata['campaign_key'] : null;
        $primary = AffiliateBudgetCommitment::query()
            ->forOwner(includeGlobal: true)
            ->whereKey($conversion->budget_commitment_id)
            ->lockForUpdate()
            ->first();
        $budgetCurrency = $primary !== null
            ? (string) $primary->currency
            : mb_strtoupper((string) $conversion->commission_currency);
        $periodType = $primary !== null && $primary->period_type !== ''
            ? (string) $primary->period_type
            : ($primary !== null && $primary->period_start === '2000-01-01' ? 'lifetime' : 'monthly');
        $period = $this->periodFor($occurredAt, $periodType);
        $scopes = $this->scopes($conversion->affiliate_program_id, (string) $conversion->affiliate_id, $campaignKey, []);
        $scopeRows = [];

        if ($primary !== null) {
            $scopeRows[] = $primary;
        }

        foreach ($scopes as $scope) {
            $row = AffiliateBudgetCommitment::query()
                ->forOwner(includeGlobal: true)
                ->where('scope_type', $scope['scope_type'])
                ->where('scope_key', $scope['scope_key'])
                ->where('currency', $budgetCurrency)
                ->where('period_start', $period[0])
                ->where('period_end', $period[1])
                ->lockForUpdate()
                ->first();

            if ($row !== null && ! in_array((string) $row->getKey(), array_map(static fn (AffiliateBudgetCommitment $r): string => (string) $r->getKey(), $scopeRows), true)) {
                $scopeRows[] = $row;
            }
        }

        return ['rows' => $scopeRows, 'currency' => $budgetCurrency];
    }

    private function proportionalRelease(int $reservedMinor, int $reversedCommission, int $originalCommission): int
    {
        if ($originalCommission < 1) {
            throw new LogicException('Proportional budget release requires a positive original commission.');
        }

        return BigDecimal::of($reservedMinor)
            ->multipliedBy($reversedCommission)
            ->dividedBy($originalCommission, 0, RoundingMode::HalfUp)
            ->toInt();
    }

    /** @return array{commitment_id: null, committed_minor: 0, committed_count: 0, exhausted: false, currency: string, requested_minor: 0, shortfall_minor: 0} */
    private function noCommit(string $currency): array
    {
        return [
            'commitment_id' => null,
            'committed_minor' => 0,
            'committed_count' => 0,
            'exhausted' => false,
            'currency' => $currency,
            'requested_minor' => 0,
            'shortfall_minor' => 0,
        ];
    }

    private function normalizeCurrency(string $currency): string
    {
        $normalized = mb_strtoupper(mb_trim($currency));

        if (! preg_match('/^[A-Z]{3}$/D', $normalized)) {
            throw new InvalidArgumentException('Budget currency must be a three-letter currency code.');
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $budgetTerms
     * @return list<array{scope_type: string, scope_key: string, program_id: string|null, affiliate_id: string|null, campaign_key: string|null, ceiling_minor: int|null, count_ceiling: int|null}>
     */
    private function scopes(?string $programId, string $affiliateId, ?string $campaignKey, array $budgetTerms): array
    {
        $campaigns = is_array($budgetTerms['campaigns'] ?? null) ? $budgetTerms['campaigns'] : [];
        $campaignCounts = is_array($budgetTerms['campaign_counts'] ?? null) ? $budgetTerms['campaign_counts'] : [];

        return [
            [
                'scope_type' => 'program',
                'scope_key' => $this->scopeKey('program', $programId, null, null),
                'program_id' => $programId,
                'affiliate_id' => null,
                'campaign_key' => null,
                'ceiling_minor' => isset($budgetTerms['program_minor']) && is_numeric($budgetTerms['program_minor']) ? (int) $budgetTerms['program_minor'] : null,
                'count_ceiling' => isset($budgetTerms['program_count']) && is_numeric($budgetTerms['program_count']) ? (int) $budgetTerms['program_count'] : null,
            ],
            [
                'scope_type' => 'member',
                'scope_key' => $this->scopeKey('member', $programId, $affiliateId, null),
                'program_id' => $programId,
                'affiliate_id' => $affiliateId,
                'campaign_key' => null,
                'ceiling_minor' => isset($budgetTerms['member_minor']) && is_numeric($budgetTerms['member_minor']) ? (int) $budgetTerms['member_minor'] : null,
                'count_ceiling' => isset($budgetTerms['member_count']) && is_numeric($budgetTerms['member_count']) ? (int) $budgetTerms['member_count'] : null,
            ],
            [
                'scope_type' => 'campaign',
                'scope_key' => $this->scopeKey('campaign', $programId, null, $campaignKey),
                'program_id' => $programId,
                'affiliate_id' => null,
                'campaign_key' => $campaignKey,
                'ceiling_minor' => $campaignKey !== null && isset($campaigns[$campaignKey]) && is_numeric($campaigns[$campaignKey]) ? (int) $campaigns[$campaignKey] : null,
                'count_ceiling' => $campaignKey !== null && isset($campaignCounts[$campaignKey]) && is_numeric($campaignCounts[$campaignKey]) ? (int) $campaignCounts[$campaignKey] : null,
            ],
        ];
    }

    private function scopeKey(string $scopeType, ?string $programId, ?string $affiliateId, ?string $campaignKey): string
    {
        return hash('sha256', implode('|', [
            $scopeType,
            $programId ?? '',
            $affiliateId ?? '',
            $campaignKey ?? '',
        ]));
    }

    /** @return array{string, string} */
    private function periodFor(CarbonImmutable $at, string $period): array
    {
        return match ($period) {
            'lifetime' => ['2000-01-01', '2999-12-31'],
            'daily' => [$at->startOfDay()->toDateString(), $at->endOfDay()->toDateString()],
            'annual' => [$at->startOfYear()->toDateString(), $at->endOfYear()->toDateString()],
            'monthly' => [$at->startOfMonth()->toDateString(), $at->endOfMonth()->toDateString()],
            default => throw new InvalidArgumentException("Unsupported budget period [{$period}]."),
        };
    }

    /**
     * @param  array{scope_type: string, scope_key: string, program_id: string|null, affiliate_id: string|null, campaign_key: string|null, ceiling_minor: int|null, count_ceiling: int|null}  $scope
     * @param  array{string, string}  $period
     */
    private function lockScopeRow(
        array $scope,
        string $currency,
        array $period,
        string $periodType,
        ?string $policyVersionId,
        ?CarbonImmutable $policyEffectiveFrom,
        ?int $policyVersionNumber,
    ): AffiliateBudgetCommitment {
        $row = AffiliateBudgetCommitment::query()
            ->forOwner(includeGlobal: true)
            ->where('scope_type', $scope['scope_type'])
            ->where('scope_key', $scope['scope_key'])
            ->where('currency', $currency)
            ->where('period_start', $period[0])
            ->where('period_end', $period[1])
            ->lockForUpdate()
            ->first();

        if ($row !== null) {
            $updates = $this->policyCapUpdates($row, $scope, $policyVersionId, $policyEffectiveFrom, $policyVersionNumber);

            if ($updates !== []) {
                $row->forceFill($updates)->save();
            }

            return $row;
        }

        $connection = (new AffiliateBudgetCommitment)->getConnection();

        try {
            $row = $connection->transaction(function () use ($scope, $currency, $period, $periodType, $policyVersionId, $policyEffectiveFrom, $policyVersionNumber): AffiliateBudgetCommitment {
                $row = new AffiliateBudgetCommitment;
                $row->forceFill([
                    'scope_type' => $scope['scope_type'],
                    'scope_key' => $scope['scope_key'],
                    'program_id' => $scope['program_id'],
                    'affiliate_id' => $scope['affiliate_id'],
                    'campaign_key' => $scope['campaign_key'],
                    'currency' => $currency,
                    'period_start' => $period[0],
                    'period_end' => $period[1],
                    'period_type' => $periodType,
                    'policy_version_id' => $policyVersionId,
                    'policy_version_number' => $policyVersionNumber,
                    'policy_effective_from' => $policyEffectiveFrom,
                    'ceiling_minor' => $scope['ceiling_minor'],
                    'committed_minor' => 0,
                    'released_minor' => 0,
                    'count_ceiling' => $scope['count_ceiling'],
                    'committed_count' => 0,
                ]);

                if (! $row->save()) {
                    throw new LogicException('Budget commitment creation was cancelled.');
                }

                return $row;
            }, attempts: 1);
        } catch (QueryException $exception) {
            if ((string) ($exception->errorInfo[0] ?? $exception->getCode()) !== '23505') {
                throw $exception;
            }

            return $this->lockScopeRow($scope, $currency, $period, $periodType, $policyVersionId, $policyEffectiveFrom, $policyVersionNumber);
        }

        return $row;
    }

    /**
     * @param  array{scope_type: string, scope_key: string, program_id: string|null, affiliate_id: string|null, campaign_key: string|null, ceiling_minor: int|null, count_ceiling: int|null}  $scope
     * @return array<string, mixed>
     */
    private function policyCapUpdates(
        AffiliateBudgetCommitment $row,
        array $scope,
        ?string $policyVersionId,
        ?CarbonImmutable $policyEffectiveFrom,
        ?int $policyVersionNumber,
    ): array {
        $metadataProvided = $policyVersionId !== null || $policyEffectiveFrom !== null || $policyVersionNumber !== null;
        $rowHasMetadata = $row->policy_version_id !== null || $row->policy_effective_from !== null || $row->policy_version_number !== null;

        if ($metadataProvided && ! $this->incomingPolicyApplies($row, $policyVersionId, $policyEffectiveFrom, $policyVersionNumber)) {
            return [];
        }

        if (! $metadataProvided && $rowHasMetadata) {
            return [];
        }

        return [
            'ceiling_minor' => $scope['ceiling_minor'],
            'count_ceiling' => $scope['count_ceiling'],
            'policy_version_id' => $policyVersionId ?? $row->policy_version_id,
            'policy_version_number' => $policyVersionNumber ?? $row->policy_version_number,
            'policy_effective_from' => $policyEffectiveFrom ?? $row->policy_effective_from,
        ];
    }

    private function incomingPolicyApplies(
        AffiliateBudgetCommitment $row,
        ?string $policyVersionId,
        ?CarbonImmutable $policyEffectiveFrom,
        ?int $policyVersionNumber,
    ): bool {
        if ($policyVersionId !== null && $row->policy_version_id === $policyVersionId) {
            return true;
        }

        if ($row->policy_version_id === null && $row->policy_effective_from === null && $row->policy_version_number === null) {
            return true;
        }

        if ($policyEffectiveFrom !== null && $row->policy_effective_from !== null && ! $policyEffectiveFrom->equalTo($row->policy_effective_from)) {
            return $policyEffectiveFrom->greaterThan($row->policy_effective_from);
        }

        if ($policyEffectiveFrom !== null && $row->policy_effective_from === null) {
            return true;
        }

        if ($policyEffectiveFrom === null && $row->policy_effective_from !== null) {
            return false;
        }

        if ($policyVersionNumber !== null && $row->policy_version_number !== null) {
            return $policyVersionNumber > $row->policy_version_number;
        }

        return $policyVersionNumber !== null;
    }
}
