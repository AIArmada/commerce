<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Exceptions\FinancialValuationUnavailable;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionPricing;
use AIArmada\Affiliates\Features\Commissions\Api\PerformanceBonusCalculation;
use AIArmada\Affiliates\Features\Conversions\Api\PerformanceBonusPosting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Support\BonusMonth;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class AwardPerformanceBonuses implements PerformanceBonusPosting
{
    public function __construct(private ApplyConversionAccounting $accounting) {}

    public function award(array $bonuses): int
    {
        $connection = (new AffiliateConversion)->getConnection();

        app(AffiliateAccessGuard::class)->assertConnection(spl_object_id($connection));

        return $connection->transaction(function () use ($bonuses, $connection): int {
            $awarded = 0;
            $config = OwnerScopeConfigFactory::fromConfig('affiliates.owner');
            $owner = $config->enabled ? OwnerContext::resolveConfigured($config) : null;

            if ($config->enabled) {
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
            }

            $scope = hash('sha256', json_encode([$owner?->getMorphClass(), $owner === null ? null : (string) $owner->getKey()], JSON_THROW_ON_ERROR));
            $rankedPeriods = [];
            $rankedRecipients = [];
            $prepared = [];

            foreach ($bonuses as $bonus) {
                $entry = $this->validateBonus($bonus);
                $prepared[] = $entry;
                $period = $entry['period'];

                if ($entry['position'] === null) {
                    continue;
                }

                $position = $entry['position'];

                if (isset($rankedPeriods[$period][$position]) || isset($rankedRecipients[$period][$entry['affiliate_id']])) {
                    throw new InvalidArgumentException('Ranked bonus batch requires unique positions and recipients.');
                }

                $rankedPeriods[$period][$position] = $entry;
                $rankedRecipients[$period][$entry['affiliate_id']] = true;
            }

            ksort($rankedPeriods);
            $frozen = [];

            foreach (array_keys($rankedPeriods) as $period) {
                $prefix = "performance-bonus:rank:{$scope}:{$period}:";
                $connection->selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$prefix]);
                $query = AffiliateConversion::query()->forOwner($owner);

                if ($config->enabled) {
                    $query->where('owner_type', $owner?->getMorphClass())
                        ->where('owner_id', $owner === null ? null : (string) $owner->getKey());
                }

                $frozen[$period] = $query->whereNotNull('performance_bonus_key')
                    ->where('metadata->bonus_type', 'top_performer')
                    ->where('metadata->metrics->period', $period)
                    ->exists();
            }

            $pending = array_values(array_filter($prepared, static fn (array $bonus): bool => $bonus['position'] === null || ! ($frozen[$bonus['period']] ?? false)));
            $ids = array_values(array_unique(array_column($pending, 'affiliate_id')));
            sort($ids);
            $profiles = app(AffiliateProfileReader::class);
            $recipients = [];

            foreach ($ids as $id) {
                $recipients[$id] = $profiles->lock($id, spl_object_id($connection));
            }

            foreach ($rankedPeriods as $period => $submitted) {
                if ($frozen[$period]) {
                    continue;
                }

                $range = BonusMonth::parse($period);

                if ($range === null) {
                    throw new FinancialValuationUnavailable('Ranked bonus period is unavailable.');
                }

                $expected = [];

                foreach (app(PerformanceBonusCalculation::class)->calculatePerformanceBonuses('top_performer', $range[0], $range[1]) as $bonus) {
                    $entry = $this->validateBonus($bonus);

                    if ($entry['position'] === null || $entry['period'] !== $period || isset($expected[$entry['position']])) {
                        throw new FinancialValuationUnavailable('Authoritative ranked bonus evidence is invalid.');
                    }

                    $expected[$entry['position']] = $entry;
                }

                ksort($submitted);
                ksort($expected);

                if ($submitted !== $expected) {
                    throw new FinancialValuationUnavailable('Ranked bonus batch does not match the complete current closed-month calculation.');
                }
            }

            $pricing = app(CommissionPricing::class);
            $outcomes = [];

            foreach ($pending as $index => $bonus) {
                $affiliate = $recipients[$bonus['affiliate_id']];

                if ($affiliate === null || ! $affiliate->active || ! $affiliate->commercial) {
                    if ($bonus['position'] !== null) {
                        throw new FinancialValuationUnavailable('Ranked bonus recipient is no longer eligible; recalculate the entire batch.');
                    }

                    unset($pending[$index]);

                    continue;
                }

                if ($config->enabled && ($affiliate->reference->ownerType !== $owner?->getMorphClass() || $affiliate->reference->ownerId !== ($owner === null ? null : (string) $owner->getKey()))) {
                    throw new InvalidArgumentException('Bonus recipient is outside the exact award owner scope.');
                }

                $amount = $pricing->clamp($bonus['amount_minor']);
                $pending[$index]['amount_minor'] = $amount;

                if ($bonus['position'] !== null) {
                    $outcomes[$bonus['period']][$bonus['position']] = [
                        'position' => $bonus['position'],
                        'affiliate_id' => $bonus['affiliate_id'],
                        'currency' => $bonus['currency'],
                        'amount_minor' => $amount,
                        'metrics' => $bonus['metrics'],
                    ];
                }
            }

            foreach ($outcomes as &$outcome) {
                ksort($outcome);
                $outcome = array_values($outcome);
            }

            unset($outcome);

            foreach ($pending as $bonus) {
                $period = $bonus['period'];
                $ranked = $bonus['position'] !== null;
                $affiliate = $recipients[$bonus['affiliate_id']] ?? throw new FinancialValuationUnavailable('Bonus recipient lock is unavailable.');

                $performanceBonusKey = $ranked
                    ? "performance-bonus:rank:{$scope}:{$period}:" . $bonus['position']
                    : implode(':', ['performance-bonus', $affiliate->reference->id, $bonus['bonus_type'], $period]);

                $currency = $bonus['currency'];

                $conversion = AffiliateConversion::query()->forOwner($owner)->firstOrNew(
                    ['performance_bonus_key' => $performanceBonusKey],
                    [
                        'affiliate_id' => $affiliate->reference->id,
                        'affiliate_code' => $affiliate->code,
                        'external_reference' => 'BONUS-' . $period . '-' . mb_strtoupper(mb_substr(md5($performanceBonusKey), 0, 8)),
                        'performance_bonus_key' => $performanceBonusKey,
                        'subtotal_minor' => 0,
                        'commission_minor' => $bonus['amount_minor'],
                        'commission_currency' => $currency,
                        'status' => ApprovedConversion::class,
                        'occurred_at' => CarbonImmutable::now(),
                        'metadata' => [
                            'type' => 'performance_bonus',
                            'bonus_type' => $bonus['bonus_type'],
                            'reason' => $bonus['reason'],
                            'metrics' => $bonus['metrics'],
                            ...($ranked ? ['ranking_outcome' => ['scope' => $scope, 'period' => $period, 'awards' => $outcomes[$period]]] : []),
                        ],
                    ],
                );

                if (! $conversion->exists) {
                    $conversion->forceFill([
                        'owner_type' => $owner?->getMorphClass(),
                        'owner_id' => $owner === null ? null : (string) $owner->getKey(),
                    ]);

                    if (! $conversion->save()) {
                        throw new FinancialValuationUnavailable('Bonus conversion creation was cancelled.');
                    }
                }

                if ($ranked && ! $conversion->wasRecentlyCreated) {
                    throw new FinancialValuationUnavailable('Ranked award identity conflicts with the accepted batch.');
                }

                if ($conversion->wasRecentlyCreated) {
                    $this->accounting->handle($conversion);
                }

                $awarded += (int) $conversion->wasRecentlyCreated;
            }

            return $awarded;
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $bonus
     * @return array{affiliate_id: string, bonus_type: string, currency: string, amount_minor: int, reason: string, metrics: array<string, mixed>, period: string, position: int|null}
     */
    private function validateBonus(array $bonus): array
    {
        $metrics = $bonus['metrics'] ?? null;
        $affiliateId = $bonus['affiliate_id'] ?? null;
        $type = $bonus['bonus_type'] ?? null;
        $currency = $bonus['currency'] ?? null;
        $amount = $bonus['amount_minor'] ?? null;
        $reason = $bonus['reason'] ?? null;

        if (! is_array($metrics) || ! is_string($affiliateId) || $affiliateId === '' || ! is_string($type) || $type === '' || ! is_string($reason)) {
            throw new InvalidArgumentException('Bonus identity and metrics are required.');
        }

        if (($metrics['cross_scope_preview'] ?? false) !== false) {
            throw new FinancialValuationUnavailable('Cross-scope bonus previews cannot be posted. Recalculate in the exact award owner scope.');
        }

        $period = $metrics['period'] ?? null;

        if (! is_string($period) || ! preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/D', $period) || ! is_string($currency) || ! preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new InvalidArgumentException('Bonus posting requires an explicit period and currency.');
        }

        $range = BonusMonth::parse($period);

        if ($range === null || ! BonusMonth::isClosed($range[1])) {
            throw new FinancialValuationUnavailable('Monthly bonuses can only be posted for closed periods.');
        }

        if (($metrics['observed_from'] ?? null) !== $range[0]->format('Y-m-d\TH:i:s.uP')
            || ($metrics['observed_until'] ?? null) !== $range[1]->format('Y-m-d\TH:i:s.uP')) {
            throw new FinancialValuationUnavailable('Monthly bonuses require a complete closed-month observation.');
        }

        if (! is_int($amount) || $amount < 0) {
            throw new InvalidArgumentException('Bonus amount must be a nonnegative integer.');
        }

        $position = null;

        if ($type === 'top_performer') {
            $position = $metrics['position'] ?? null;

            if (! is_int($position) || $position < 1 || $position > 3) {
                throw new InvalidArgumentException('Ranked bonus requires a valid position.');
            }
        }

        return [
            'affiliate_id' => $affiliateId,
            'bonus_type' => $type,
            'currency' => $currency,
            'amount_minor' => $amount,
            'reason' => $reason,
            'metrics' => $metrics,
            'period' => $period,
            'position' => $position,
        ];
    }
}
