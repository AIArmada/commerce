<?php

declare(strict_types=1);

use AIArmada\Affiliates\Contracts\FinancialRevenueRateProvider;
use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRuleCalculation;
use AIArmada\Affiliates\Features\Commissions\Api\PerformanceBonusCalculation;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use AIArmada\Affiliates\Features\Conversions\Actions\ApplyConversionAccounting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramEligibilityReader;
use AIArmada\Affiliates\Features\Programs\Api\TierQualificationReader;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramTier;
use AIArmada\Affiliates\Features\Upline\Api\RankQualificationApi;
use AIArmada\Affiliates\Features\Upline\Models\AffiliateRank;
use AIArmada\Affiliates\Settings\AffiliateBonusSettings;
use AIArmada\Affiliates\Settings\AffiliatePayoutSettings;
use AIArmada\Affiliates\States\Active;
use AIArmada\Affiliates\Support\PayoutMinimums;
use AIArmada\CommerceSupport\Data\RecordReference;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

beforeEach(function (): void {
    Artisan::call('settings:clear-cache');
});

function denominationsAffiliate(string $code = 'DENOM001'): Affiliate
{
    return Affiliate::create([
        'code' => $code,
        'name' => 'Denomination Test',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

function denominationsConversion(Affiliate $affiliate, int $valueMinor, string $reference, array $overrides = []): AffiliateConversion
{
    return AffiliateConversion::create(array_merge([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'order_reference' => $reference,
        'value_minor' => $valueMinor,
        'commission_minor' => (int) ($valueMinor / 10),
        'commission_currency' => 'MYR',
        'status' => ApprovedConversion::class,
        'occurred_at' => CarbonImmutable::now()->startOfMonth()->addDay(),
    ], $overrides));
}

function denominationsRates(): void
{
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
function denominationsBonusSettings(array $overrides): void
{
    AffiliateBonusSettings::fake($overrides);
}

test('payout minimums resolve per currency with a default fallback', function (): void {
    (new AffiliatePayoutSettings(['minimumAmount' => 5000, 'minimumAmountsByCurrency' => ['USD' => 1000]]))->save();

    expect(PayoutMinimums::forCurrency('USD'))->toBe(1000)
        ->and(PayoutMinimums::forCurrency('usd'))->toBe(1000)
        ->and(PayoutMinimums::forCurrency('MYR'))->toBe(5000);
});

test('new balances inherit the minimum of their own currency', function (): void {
    (new AffiliatePayoutSettings(['minimumAmount' => 5000, 'minimumAmountsByCurrency' => ['USD' => 1000]]))->save();

    $affiliate = denominationsAffiliate();
    $conversion = denominationsConversion($affiliate, 40000, 'ORD-DENOM-001', ['commission_currency' => 'USD']);

    app(ApplyConversionAccounting::class)->handle($conversion);

    expect(AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'USD')->first()?->minimum_payout_minor)->toBe(1000);
});

test('volume tiers measure the boundary in the tier currency', function (): void {
    denominationsRates();
    $affiliate = denominationsAffiliate('DENOM002');

    AffiliateVolumeTier::create([
        'name' => 'MYR Tier',
        'min_volume_minor' => 40000,
        'max_volume_minor' => null,
        'commission_rate_basis_points' => 1500,
        'period' => 'monthly',
        'currency' => 'MYR',
    ]);

    denominationsConversion($affiliate, 40000, 'ORD-DENOM-002');

    $result = app(CommissionRuleCalculation::class)->calculate((string) $affiliate->getKey(), 10000);

    expect($result->volumeBonusMinor)->toBe(500)
        ->and($result->finalCommissionMinor)->toBe(1500);
});

test('program tier upgrades measure revenue in the tier currency', function (): void {
    denominationsRates();
    $affiliate = denominationsAffiliate('DENOM003');

    $program = AffiliateProgram::create([
        'name' => 'Denomination Program',
        'slug' => 'denomination-program',
        'status' => ProgramStatus::Active,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'cookie_lifetime_days' => 30,
    ]);

    $tier = AffiliateProgramTier::create([
        'program_id' => $program->id,
        'name' => 'Silver',
        'level' => 2,
        'commission_rate_basis_points' => 1000,
        'min_conversions' => 1,
        'min_revenue' => 40000,
        'min_revenue_currency' => 'MYR',
    ]);

    $link = AffiliateLink::create([
        'affiliate_id' => $affiliate->id,
        'program_id' => $program->id,
        'destination_url' => 'https://example.com/landing',
        'tracking_url' => 'https://example.com/landing?ref=DENOM003',
    ]);

    denominationsConversion($affiliate, 40000, 'ORD-DENOM-003', ['affiliate_link_id' => $link->id]);

    expect(app(TierQualificationReader::class)->qualifies($affiliate->id, $program->id, $tier->id))->toBeTrue();
});

test('program eligibility honors a denominated revenue rule', function (): void {
    denominationsRates();
    $affiliate = denominationsAffiliate('DENOM004');

    $program = AffiliateProgram::create([
        'name' => 'Eligibility Program',
        'slug' => 'eligibility-program',
        'status' => ProgramStatus::Active,
        'visibility' => ProgramVisibility::Public,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'cookie_lifetime_days' => 30,
        'eligibility_rules' => ['min_revenue' => 40000, 'min_revenue_currency' => 'MYR'],
    ]);

    denominationsConversion($affiliate, 40000, 'ORD-DENOM-004-FUTURE', ['occurred_at' => CarbonImmutable::now()->addDay()]);
    expect(app(ProgramEligibilityReader::class)->canJoin((string) $affiliate->getKey(), (string) $program->getKey()))->toBeFalse();

    denominationsConversion($affiliate, 40000, 'ORD-DENOM-004', ['occurred_at' => CarbonImmutable::now()->subSecond()]);

    expect(app(ProgramEligibilityReader::class)->canJoin((string) $affiliate->getKey(), (string) $program->getKey()))->toBeTrue();
});

test('top performer threshold compares in its declared currency', function (): void {
    denominationsRates();
    denominationsBonusSettings([
        'topPerformerEnabled' => true,
        'topPerformerPositions' => [1 => 5000],
        'topPerformerMinRevenue' => 9000,
        'topPerformerMinRevenueCurrency' => 'USD',
    ]);

    $affiliate = denominationsAffiliate('DENOM005');
    denominationsConversion($affiliate, 40000, 'ORD-DENOM-005');

    $bonuses = app(PerformanceBonusCalculation::class)->calculatePerformanceBonuses(
        CommissionRuleType::TopPerformer->value,
        CarbonImmutable::now()->startOfMonth(),
        CarbonImmutable::now()->endOfMonth(),
    );

    expect($bonuses)->toBe([]);
});

test('growth previous-revenue floor compares in its declared currency', function (): void {
    denominationsRates();
    denominationsBonusSettings([
        'growthEnabled' => true,
        'growthBonusAmount' => 10000,
        'growthMinGrowthPercent' => 25,
        'growthMinPreviousRevenue' => 37000,
        'growthMinPreviousRevenueCurrency' => 'MYR',
    ]);

    $affiliate = denominationsAffiliate('DENOM006');

    denominationsConversion($affiliate, 40000, 'ORD-DENOM-006A', [
        'occurred_at' => CarbonImmutable::now()->subMonth()->startOfMonth()->addDay(),
    ]);
    denominationsConversion($affiliate, 80000, 'ORD-DENOM-006B');

    $bonuses = app(PerformanceBonusCalculation::class)->calculatePerformanceBonuses(
        CommissionRuleType::Growth->value,
        CarbonImmutable::now()->startOfMonth(),
        CarbonImmutable::now()->endOfMonth(),
    );

    expect($bonuses)->toHaveCount(1)
        ->and($bonuses[0]['affiliate_id'])->toBe($affiliate->id);
});

test('rank qualification measures sales in the rank currency', function (): void {
    denominationsRates();
    $affiliate = denominationsAffiliate('DENOM007');

    $rank = AffiliateRank::create([
        'name' => 'Silver',
        'slug' => 'silver-denom',
        'level' => 2,
        'commission_rate_basis_points' => 100,
        'min_personal_sales' => 40000,
        'min_team_sales' => 0,
        'min_active_downlines' => 0,
        'currency' => 'MYR',
    ]);

    denominationsConversion($affiliate, 40000, 'ORD-DENOM-007');

    expect(app(RankQualificationApi::class)->evaluate((string) $affiliate->getKey())?->id)->toBe($rank->id);
});
