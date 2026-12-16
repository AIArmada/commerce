<?php

declare(strict_types=1);

use AIArmada\Affiliates\Contracts\FinancialRevenueRateProvider;
use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Exceptions\FinancialValuationUnavailable;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRuleCalculation;
use AIArmada\Affiliates\Features\Commissions\Api\PerformanceBonusCalculation;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionStatisticsReader;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramEnrollment;
use AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramTierManagement;
use AIArmada\Affiliates\Features\Programs\Api\TierQualificationReader;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramTier;
use AIArmada\Affiliates\Features\Upline\Api\RankQualificationApi;
use AIArmada\Affiliates\Settings\AffiliateBonusSettings;
use AIArmada\Affiliates\States\Active;
use AIArmada\Affiliates\Support\RevenueVolume;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Settings\ExchangeRateSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

beforeEach(function (): void {
    Artisan::call('settings:clear-cache');
});

function makeThresholdAffiliate(string $code, string $currency = 'USD'): Affiliate
{
    return Affiliate::create([
        'code' => $code . '-' . uniqid(),
        'name' => 'Threshold Test',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => $currency,
    ]);
}

function recordThresholdConversion(Affiliate $affiliate, int $valueMinor, string $currency, string $ref, CarbonImmutable $at, ?string $linkId = null): void
{
    AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subject_key' => 'order:' . $ref,
        'subject_instance' => 'share',
        'external_reference' => $ref,
        'conversion_type' => 'purchase',
        'subtotal_minor' => $valueMinor,
        'value_minor' => $valueMinor,
        'commission_minor' => 0,
        'commission_currency' => $currency,
        'affiliate_link_id' => $linkId,
        'status' => ApprovedConversion::class,
        'occurred_at' => $at,
    ]);
}

function withThresholdRates(): void
{
    config(['affiliates.currency.default' => 'USD']);
    app()->instance(FinancialRevenueRateProvider::class, new class implements FinancialRevenueRateProvider
    {
        public function rate(string $from, string $to, DateTimeInterface $asOf, ?RecordReference $owner): ?string
        {
            return match ([$from, $to]) {
                ['USD', 'MYR'] => '4.7',
                ['MYR', 'USD'] => '0.2127659574468085106382978723404255',
                default => null,
            };
        }
    });
}

/**
 * @param  array<string, mixed>  $overrides
 */
function thresholdBonusSettings(array $overrides): void
{
    AffiliateBonusSettings::fake($overrides);
}

describe('RevenueVolume', function (): void {
    test('converts mixed legs when rates exist', function (): void {
        withThresholdRates();

        expect(RevenueVolume::measurableIn(['USD' => 10000, 'MYR' => 47000], 'USD'))->toBe(20000);
    });

    test('rejects incomplete financial evidence even when reporting rates exist', function (): void {
        config(['affiliates.currency.default' => 'USD']);
        (new ExchangeRateSettings(['base' => 'USD', 'rates' => ['MYR' => 4.7], 'history' => []]))->save();

        expect(fn (): int => RevenueVolume::measurableIn(['USD' => 10000, 'MYR' => -47000], 'USD'))->toThrow(FinancialValuationUnavailable::class);
        expect(fn (): int => RevenueVolume::measurableIn(['MYR' => 47000], 'USD'))->toThrow(FinancialValuationUnavailable::class);
        expect(RevenueVolume::measurableIn([], 'USD'))->toBe(0)
            ->and(RevenueVolume::measurableIn(['USD' => PHP_INT_MIN], 'USD'))->toBe(PHP_INT_MIN);
    });
});

describe('multicurrency threshold comparisons', function (): void {
    test('volume tiers measure converted volume', function (): void {
        withThresholdRates();
        $affiliate = makeThresholdAffiliate('VOL');

        AffiliateVolumeTier::create([
            'program_id' => null,
            'name' => 'High Roller',
            'min_volume_minor' => 150000,
            'max_volume_minor' => null,
            'commission_rate_basis_points' => 2000,
            'currency' => 'USD',
        ]);

        $now = CarbonImmutable::now();
        recordThresholdConversion($affiliate, 60000, 'USD', 'VOL-USD', $now);
        recordThresholdConversion($affiliate, 470000, 'MYR', 'VOL-MYR', $now);

        $result = app(CommissionRuleCalculation::class)->calculate((string) $affiliate->getKey(), 10000, []);

        expect($result->volumeBonusMinor)->toBe(1000);
    });

    test('historical volume pricing uses the occurrence date instead of current rates', function (): void {
        config(['affiliates.currency.default' => 'USD']);
        $affiliate = makeThresholdAffiliate('HIST');
        $date = CarbonImmutable::parse('2025-06-20 12:00:00');

        AffiliateVolumeTier::create([
            'program_id' => null,
            'name' => 'Historical tier',
            'min_volume_minor' => 150000,
            'max_volume_minor' => null,
            'commission_rate_basis_points' => 2000,
            'currency' => 'USD',
        ]);

        recordThresholdConversion($affiliate, 60000, 'USD', 'HIST-USD', $date->subDay());
        recordThresholdConversion($affiliate, 470000, 'MYR', 'HIST-MYR', $date->subDay());

        app()->instance(FinancialRevenueRateProvider::class, new class implements FinancialRevenueRateProvider
        {
            public function rate(string $from, string $to, DateTimeInterface $asOf, ?RecordReference $owner): ?string
            {
                if ($from !== 'MYR' || $to !== 'USD') {
                    return null;
                }

                return match ($asOf->format('Y-m-d')) {
                    '2025-06-20' => '0.2127659574468085106382978723404255',
                    '2025-06-21' => '0.05',
                    default => null,
                };
            }
        });

        $calculator = app(CommissionRuleCalculation::class);
        expect($calculator->calculate((string) $affiliate->getKey(), 10000, occurredAt: $date)->volumeBonusMinor)->toBe(1000);

        (new ExchangeRateSettings(['base' => 'USD', 'rates' => ['MYR' => 20], 'history' => []]))->save();

        expect($calculator->calculate((string) $affiliate->getKey(), 10000, occurredAt: $date)->volumeBonusMinor)->toBe(1000)
            ->and($calculator->calculate((string) $affiliate->getKey(), 10000, occurredAt: $date->addDay())->volumeBonusMinor)->toBe(0);
        expect(fn () => $calculator->calculate((string) $affiliate->getKey(), 10000, occurredAt: $date->addDays(2)))
            ->toThrow(FinancialValuationUnavailable::class);
    });

    test('volume tiers defer pricing without complete approved rates', function (): void {
        config(['affiliates.currency.default' => 'USD']);
        config(['commerce-support.currency.exchange_rates' => ['base' => 'USD', 'rates' => []]]);
        $affiliate = makeThresholdAffiliate('VOL');

        AffiliateVolumeTier::create([
            'program_id' => null,
            'name' => 'High Roller',
            'min_volume_minor' => 150000,
            'max_volume_minor' => null,
            'commission_rate_basis_points' => 2000,
            'currency' => 'USD',
        ]);

        $now = CarbonImmutable::now();
        recordThresholdConversion($affiliate, 60000, 'USD', 'VOL-USD', $now);
        recordThresholdConversion($affiliate, 470000, 'MYR', 'VOL-MYR', $now);

        expect(fn () => app(CommissionRuleCalculation::class)->calculate((string) $affiliate->getKey(), 10000, []))
            ->toThrow(FinancialValuationUnavailable::class);
    });

    test('growth bonuses compare converted revenue', function (): void {
        withThresholdRates();
        thresholdBonusSettings([
            'growthEnabled' => true,
            'growthMinGrowthPercent' => 50,
            'growthMinPreviousRevenue' => 10000,
            'growthBonusAmount' => 7500,
        ]);
        $affiliate = makeThresholdAffiliate('GRO');

        $from = CarbonImmutable::now()->startOfMonth();
        $to = CarbonImmutable::now()->endOfMonth();
        recordThresholdConversion($affiliate, 50000, 'USD', 'GRO-PREV', $from->subMonth()->addDays(10));
        recordThresholdConversion($affiliate, 60000, 'USD', 'GRO-CUR-USD', $from->addDays(5));
        recordThresholdConversion($affiliate, 235000, 'MYR', 'GRO-CUR-MYR', $from->addDays(6));

        $bonuses = app(PerformanceBonusCalculation::class)->calculatePerformanceBonuses(
            CommissionRuleType::Growth->value,
            $from,
            $to
        );

        expect($bonuses)->toHaveCount(1)
            ->and($bonuses[0]['affiliate_id'])->toBe($affiliate->id)
            ->and($bonuses[0]['metrics']['growth_percentage'])->toEqual(120.0);
    });

    test('leaderboard ranks on converted revenue', function (): void {
        withThresholdRates();
        thresholdBonusSettings([
            'topPerformerEnabled' => true,
            'topPerformerMinRevenue' => 0,
            'topPerformerPositions' => [1 => 1000, 2 => 500],
        ]);

        $usdAffiliate = makeThresholdAffiliate('TOP-USD');
        $myrAffiliate = makeThresholdAffiliate('TOP-MYR', 'MYR');

        $from = CarbonImmutable::now()->startOfMonth();
        $to = CarbonImmutable::now()->endOfMonth();
        recordThresholdConversion($usdAffiliate, 50000, 'USD', 'TOP-USD-1', $from->addDays(5));
        recordThresholdConversion($myrAffiliate, 470000, 'MYR', 'TOP-MYR-1', $from->addDays(5));

        $bonuses = app(PerformanceBonusCalculation::class)->calculatePerformanceBonuses(
            CommissionRuleType::TopPerformer->value,
            $from,
            $to
        );
        $byAffiliate = collect($bonuses)->keyBy('affiliate_id');

        expect($byAffiliate[$myrAffiliate->id]['metrics']['position'])->toBe(1)
            ->and($byAffiliate[$usdAffiliate->id]['metrics']['position'])->toBe(2);
    });

    test('rank metrics measure converted sales', function (): void {
        withThresholdRates();
        $affiliate = makeThresholdAffiliate('RNK');

        recordThresholdConversion($affiliate, 7000, 'USD', 'RNK-USD', CarbonImmutable::now()->subDays(5));
        recordThresholdConversion($affiliate, 47000, 'MYR', 'RNK-MYR', CarbonImmutable::now()->subDays(5));

        $metrics = app(RankQualificationApi::class)->calculateMetrics((string) $affiliate->getKey());

        expect($metrics['personal_sales'])->toBe(17000)
            ->and($metrics['lifetime_value'])->toBe(17000);
    });

    test('program tier upgrades measure converted revenue', function (): void {
        withThresholdRates();

        $program = AffiliateProgram::create([
            'name' => 'Threshold Program ' . uniqid(),
            'slug' => 'threshold-program-' . uniqid(),
            'status' => ProgramStatus::Active,
            'is_public' => true,
            'requires_approval' => false,
            'default_commission_rate_basis_points' => 500,
            'commission_type' => CommissionType::Percentage,
            'cookie_lifetime_days' => 30,
        ]);

        $tier = AffiliateProgramTier::create([
            'program_id' => $program->id,
            'name' => 'Gold',
            'level' => 3,
            'commission_rate_basis_points' => 2000,
            'min_conversions' => 2,
            'min_revenue' => 150000,
            'min_revenue_currency' => 'USD',
        ]);

        $affiliate = makeThresholdAffiliate('TUP');
        $link = AffiliateLink::create([
            'affiliate_id' => $affiliate->id,
            'program_id' => $program->id,
            'destination_url' => 'https://example.com/threshold',
            'tracking_url' => 'https://example.com/threshold?aff=' . $affiliate->code,
        ]);

        $now = CarbonImmutable::now();
        recordThresholdConversion($affiliate, 60000, 'USD', 'TUP-USD', $now, $link->id);
        recordThresholdConversion($affiliate, 470000, 'MYR', 'TUP-MYR', $now, $link->id);

        expect(app(TierQualificationReader::class)->qualifies($affiliate->id, $program->id, $tier->id))->toBeTrue();
    });
});

test('financial rates are exact dated evidence and never read reporting settings', function (): void {
    app()->instance(FinancialRevenueRateProvider::class, new class implements FinancialRevenueRateProvider
    {
        public function rate(string $from, string $to, DateTimeInterface $asOf, ?RecordReference $owner): ?string
        {
            return match ([$from, $to, $asOf->format('Y-m-d')]) {
                ['JPY', 'USD', '2026-01-01'] => '0.01',
                ['USD', 'KWD', '2026-01-01'] => '0.3',
                default => null,
            };
        }
    });
    $date = CarbonImmutable::parse('2026-01-01');

    expect(RevenueVolume::measurableIn(['JPY' => 1500, 'USD' => -100], 'USD', $date))->toBe(1400)
        ->and(RevenueVolume::measurableIn(['USD' => 2500], 'KWD', $date))->toBe(7500);
    expect(fn (): int => RevenueVolume::measurableIn(['JPY' => 1500], 'USD', $date->addDay()))->toThrow(FinancialValuationUnavailable::class);
    expect(fn (): int => RevenueVolume::measurableIn(['USD' => PHP_INT_MAX, 'JPY' => 100], 'USD', $date))->toThrow(FinancialValuationUnavailable::class);
});

it('rejects an oversized grouped financial revenue before qualification', function (): void {
    expect(fn (): int => RevenueVolume::addMinor(0, '9223372036854775808'))->toThrow(FinancialValuationUnavailable::class);
    expect(fn (): int => RevenueVolume::addMinor(PHP_INT_MAX, 1))->toThrow(FinancialValuationUnavailable::class);
    expect(RevenueVolume::addMinor('9007199254740993', '-1'))->toBe(9007199254740992);
});

it('rejects oversized PostgreSQL sums at the real qualification boundary', function (): void {
    config(['affiliates.currency.default' => 'USD']);
    $affiliate = makeThresholdAffiliate('DB-OVERFLOW');
    $now = CarbonImmutable::now();
    recordThresholdConversion($affiliate, PHP_INT_MAX, 'USD', 'DB-OVERFLOW-1', $now->subHour());
    recordThresholdConversion($affiliate, 1, 'USD', 'DB-OVERFLOW-2', $now->subHour());

    expect(fn () => app(ConversionStatisticsReader::class)->totals(
        (string) $affiliate->getKey(),
        'USD',
        spl_object_id($affiliate->getConnection()),
        until: $now,
        inclusiveUntil: true,
    ))->toThrow(FinancialValuationUnavailable::class);

    thresholdBonusSettings(['topPerformerEnabled' => true, 'topPerformerMinRevenue' => 0, 'topPerformerMinRevenueCurrency' => 'USD', 'topPerformerPositions' => [1 => 1000]]);

    expect(fn () => app(PerformanceBonusCalculation::class)->calculatePerformanceBonuses(
        CommissionRuleType::TopPerformer->value,
        $now->startOfMonth(),
        $now->endOfMonth(),
    ))->toThrow(FinancialValuationUnavailable::class);
});

it('rank metrics exclude revenue beyond the captured observation cutoff', function (): void {
    $affiliate = makeThresholdAffiliate('CUTOFF');
    $now = CarbonImmutable::now();
    recordThresholdConversion($affiliate, 1000, 'USD', 'CUTOFF-PAST', $now->subDay());
    recordThresholdConversion($affiliate, 999999, 'USD', 'CUTOFF-FUTURE', $now->addDay());

    $metrics = app(RankQualificationApi::class)->calculateMetrics((string) $affiliate->getKey());

    expect($metrics['personal_sales'])->toBe(1000)
        ->and($metrics['lifetime_value'])->toBe(1000);
});

it('defers unavailable program tier valuations without preventing another membership upgrade', function (): void {
    $program = AffiliateProgram::create([
        'name' => 'Sweep Program', 'slug' => 'sweep-program',
        'status' => ProgramStatus::Active, 'visibility' => ProgramVisibility::Public, 'requires_approval' => false,
        'commission_type' => CommissionType::Percentage, 'cookie_lifetime_days' => 30,
    ]);
    $bronze = AffiliateProgramTier::create([
        'program_id' => $program->id, 'name' => 'Bronze', 'level' => 1,
        'min_conversions' => 0, 'min_revenue' => 0, 'min_revenue_currency' => 'USD',
        'commission_rate_basis_points' => 1000,
    ]);
    $silver = AffiliateProgramTier::create([
        'program_id' => $program->id, 'name' => 'Silver', 'level' => 2,
        'min_conversions' => 1, 'min_revenue' => 100, 'min_revenue_currency' => 'USD',
        'commission_rate_basis_points' => 2000,
    ]);
    $deferred = makeThresholdAffiliate('TIER-DEFER');
    $eligible = makeThresholdAffiliate('TIER-ELIGIBLE');
    $enrollment = app(ProgramEnrollment::class);

    foreach ([[$deferred, 'JPY'], [$eligible, 'USD']] as [$affiliate, $currency]) {
        $enrollment->join($affiliate->id, $program->id);
        $link = AffiliateLink::create([
            'affiliate_id' => $affiliate->id, 'program_id' => $program->id,
            'destination_url' => 'https://example.com/landing',
            'tracking_url' => 'https://example.com/landing?ref=' . $affiliate->code,
        ]);
        recordThresholdConversion($affiliate, 1000, $currency, 'SWEEP-' . $currency, CarbonImmutable::now()->subDay(), $link->id);
    }

    $reader = app(ProgramMembershipReader::class);
    expect(app(ProgramTierManagement::class)->processUpgrades($program->id))->toBe(1)
        ->and($reader->find($deferred->id, $program->id)->tierId)->toBe($bronze->id)
        ->and($reader->find($eligible->id, $program->id)->tierId)->toBe($silver->id);
});
