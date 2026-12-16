<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Conversions\Api\BudgetCommitmentGuard;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBudgetCommitment;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use LogicException;

final readonly class CommitConversionBudget implements BudgetCommitmentGuard
{
    public function commitForConversion(?string $programId, string $affiliateId, ?string $campaignKey, string $currency, int $amountMinor, CarbonImmutable $occurredAt, array $budgetTerms): array
    {
        if ($amountMinor <= 0 || $budgetTerms === []) {
            return ['commitment_id' => null, 'committed_minor' => 0, 'exhausted' => false];
        }

        $currency = mb_strtoupper(trim($currency));
        $period = $this->periodFor($occurredAt, (string) ($budgetTerms['period'] ?? 'monthly'));
        $scopes = $this->scopes($programId, $affiliateId, $campaignKey, $budgetTerms);

        if ($scopes === []) {
            return ['commitment_id' => null, 'committed_minor' => 0, 'exhausted' => false];
        }

        $connection = (new AffiliateBudgetCommitment)->getConnection();

        return $connection->transaction(function () use ($scopes, $currency, $period, $amountMinor): array {
            $committed = $amountMinor;
            $primaryId = null;

            foreach ($scopes as $scope) {
                $row = $this->lockScopeRow($scope, $currency, $period);

                $remaining = $row->remainingMinor();

                if ($remaining !== null) {
                    $committed = min($committed, $remaining);
                }

                if ($primaryId === null) {
                    $primaryId = (string) $row->getKey();
                }
            }

            if ($committed <= 0) {
                return ['commitment_id' => $primaryId, 'committed_minor' => 0, 'exhausted' => $amountMinor > 0];
            }

            foreach ($scopes as $scope) {
                $row = $this->lockScopeRow($scope, $currency, $period);
                $row->forceFill(['committed_minor' => (int) $row->committed_minor + $committed])->save();
            }

            return [
                'commitment_id' => $primaryId,
                'committed_minor' => $committed,
                'exhausted' => $committed < $amountMinor,
            ];
        }, attempts: 3);
    }

    public function releaseForConversion(string $conversionId, ?int $amountMinor = null): void
    {
        $connection = (new AffiliateConversion)->getConnection();

        $connection->transaction(function () use ($conversionId, $amountMinor): void {
            $conversion = AffiliateConversion::forOwner()->whereKey($conversionId)->lockForUpdate()->first();

            if ($conversion === null || (int) $conversion->budget_committed_minor <= 0 || $conversion->budget_commitment_id === null) {
                return;
            }

            $release = $amountMinor === null
                ? (int) $conversion->budget_committed_minor
                : min($amountMinor, (int) $conversion->budget_committed_minor);

            if ($release <= 0) {
                return;
            }

            $occurredAt = $conversion->occurred_at !== null
                ? CarbonImmutable::instance($conversion->occurred_at)
                : CarbonImmutable::now();
            $campaignKey = is_string($conversion->metadata['campaign_key'] ?? null) ? $conversion->metadata['campaign_key'] : null;

            $primary = AffiliateBudgetCommitment::query()
                ->forOwner(includeGlobal: true)
                ->whereKey($conversion->budget_commitment_id)
                ->lockForUpdate()
                ->first();

            $periodType = $primary !== null && $primary->period_start === '2000-01-01' ? 'lifetime' : 'monthly';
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
                    ->where('currency', (string) $conversion->commission_currency)
                    ->where('period_start', $period[0])
                    ->where('period_end', $period[1])
                    ->lockForUpdate()
                    ->first();

                if ($row !== null && ! in_array((string) $row->getKey(), array_map(static fn (AffiliateBudgetCommitment $r): string => (string) $r->getKey(), $scopeRows), true)) {
                    $scopeRows[] = $row;
                }
            }

            foreach ($scopeRows as $row) {
                $row->forceFill([
                    'released_minor' => min((int) $row->released_minor + $release, (int) $row->committed_minor),
                ])->save();
            }

            $conversion->forceFill([
                'budget_committed_minor' => max(0, (int) $conversion->budget_committed_minor - $release),
            ])->save();
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $budgetTerms
     * @return list<array{scope_type: string, scope_key: string, program_id: string|null, affiliate_id: string|null, campaign_key: string|null, ceiling_minor: int|null}>
     */
    private function scopes(?string $programId, string $affiliateId, ?string $campaignKey, array $budgetTerms): array
    {
        $campaigns = is_array($budgetTerms['campaigns'] ?? null) ? $budgetTerms['campaigns'] : [];

        return [
            [
                'scope_type' => 'program',
                'scope_key' => $this->scopeKey('program', $programId, null, null),
                'program_id' => $programId,
                'affiliate_id' => null,
                'campaign_key' => null,
                'ceiling_minor' => isset($budgetTerms['program_minor']) && is_numeric($budgetTerms['program_minor']) ? (int) $budgetTerms['program_minor'] : null,
            ],
            [
                'scope_type' => 'member',
                'scope_key' => $this->scopeKey('member', $programId, $affiliateId, null),
                'program_id' => $programId,
                'affiliate_id' => $affiliateId,
                'campaign_key' => null,
                'ceiling_minor' => isset($budgetTerms['member_minor']) && is_numeric($budgetTerms['member_minor']) ? (int) $budgetTerms['member_minor'] : null,
            ],
            [
                'scope_type' => 'campaign',
                'scope_key' => $this->scopeKey('campaign', $programId, null, $campaignKey),
                'program_id' => $programId,
                'affiliate_id' => null,
                'campaign_key' => $campaignKey,
                'ceiling_minor' => $campaignKey !== null && isset($campaigns[$campaignKey]) && is_numeric($campaigns[$campaignKey]) ? (int) $campaigns[$campaignKey] : null,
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

    /**
     * @param  array{scope_type: string, scope_key: string, program_id: string|null, affiliate_id: string|null, campaign_key: string|null, ceiling_minor: int|null}  $scope
     * @return array{string, string}
     */
    private function periodFor(CarbonImmutable $at, string $period): array
    {
        if ($period === 'lifetime') {
            return ['2000-01-01', '2999-12-31'];
        }

        if ($period !== 'monthly') {
            throw new InvalidArgumentException("Unsupported budget period [{$period}].");
        }

        return [
            $at->startOfMonth()->toDateString(),
            $at->endOfMonth()->toDateString(),
        ];
    }

    /**
     * @param  array{scope_type: string, scope_key: string, program_id: string|null, affiliate_id: string|null, campaign_key: string|null, ceiling_minor: int|null}  $scope
     * @return array{string, string}
     */
    private function lockScopeRow(array $scope, string $currency, array $period): AffiliateBudgetCommitment
    {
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
            return $row;
        }

        $connection = (new AffiliateBudgetCommitment)->getConnection();

        try {
            $row = $connection->transaction(function () use ($scope, $currency, $period): AffiliateBudgetCommitment {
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
                    'ceiling_minor' => $scope['ceiling_minor'],
                    'committed_minor' => 0,
                    'released_minor' => 0,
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

            return $this->lockScopeRow($scope, $currency, $period);
        }

        return $row;
    }
}
