<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Commissions\Api\CommissionPricing;
use AIArmada\Affiliates\Features\Conversions\Api\PerformanceBonusPosting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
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

                $rankedPeriods[$period][$position] = true;
                $rankedRecipients[$period][$entry['affiliate_id']] = true;
            }

            ksort($rankedPeriods);
            $frozen = [];

            foreach (array_keys($rankedPeriods) as $period) {
                $prefix = "performance-bonus:rank:{$scope}:{$period}:";
                $connection->selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$prefix]);
                $frozen[$period] = AffiliateConversion::query()->forOwner($owner)
                    ->whereNotNull('performance_bonus_key')
                    ->where('metadata->bonus_type', 'top_performer')
                    ->where('metadata->metrics->period', $period)
                    ->exists();
            }

            foreach ($prepared as $bonus) {
                $period = $bonus['period'];
                $ranked = $bonus['position'] !== null;

                if ($ranked && ($frozen[$period] ?? false)) {
                    continue;
                }

                $affiliate = app(AffiliateProfileReader::class)->lock($bonus['affiliate_id'], spl_object_id($connection));

                if (! $affiliate || ! $affiliate->active || ! $affiliate->commercial) {
                    continue;
                }

                if ($config->enabled && ($affiliate->reference->ownerType !== $owner?->getMorphClass() || $affiliate->reference->ownerId !== ($owner === null ? null : (string) $owner->getKey()))) {
                    throw new InvalidArgumentException('Bonus recipient is outside the exact award owner scope.');
                }

                $performanceBonusKey = $ranked
                    ? "performance-bonus:rank:{$scope}:{$period}:" . $bonus['position']
                    : implode(':', ['performance-bonus', $affiliate->reference->id, $bonus['bonus_type'], $period]);

                $currency = $bonus['currency'];

                $conversion = AffiliateConversion::firstOrCreate(
                    ['performance_bonus_key' => $performanceBonusKey],
                    [
                        'affiliate_id' => $affiliate->reference->id,
                        'affiliate_code' => $affiliate->code,
                        'external_reference' => 'BONUS-' . $period . '-' . mb_strtoupper(mb_substr(md5($performanceBonusKey), 0, 8)),
                        'performance_bonus_key' => $performanceBonusKey,
                        'subtotal_minor' => 0,
                        'commission_minor' => app(CommissionPricing::class)->clamp($bonus['amount_minor']),
                        'commission_currency' => $currency,
                        'status' => ApprovedConversion::class,
                        'occurred_at' => CarbonImmutable::now(),
                        'metadata' => [
                            'type' => 'performance_bonus',
                            'bonus_type' => $bonus['bonus_type'],
                            'reason' => $bonus['reason'],
                            'metrics' => $bonus['metrics'],
                        ],
                    ],
                );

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

        $period = $metrics['period'] ?? null;

        if (! is_string($period) || ! preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/D', $period) || ! is_string($currency) || ! preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new InvalidArgumentException('Bonus posting requires an explicit period and currency.');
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
