<?php

declare(strict_types=1);

use AIArmada\Affiliates\Contracts\FinancialRevenueRateProvider;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Settings\AffiliateBonusSettings;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Settings\ExchangeRateSettings;
use Illuminate\Support\Facades\Artisan;

beforeEach(function (): void {
    Artisan::call('settings:clear-cache');

    $this->affiliate = Affiliate::create([
        'code' => 'BONUSCMD-' . uniqid(),
        'name' => 'Bonus Command Affiliate',
        'contact_email' => 'bonuscmd@example.com',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    AffiliateConversion::create([
        'affiliate_id' => $this->affiliate->id,
        'affiliate_code' => $this->affiliate->code,
        'order_reference' => 'BONUSCMD-ORDER-' . uniqid(),
        'subtotal_minor' => 10000,
        'total_minor' => 10000,
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'commission_currency' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => now()->startOfMonth()->subMonth()->addDay(),
    ]);

    AffiliateBonusSettings::fake([
        'topPerformerEnabled' => true,
        'topPerformerMinRevenue' => 0,
        'topPerformerMinRevenueCurrency' => 'USD',
        'topPerformerPositions' => [1 => 1000],
        'recruitmentEnabled' => false,
        'consistencyEnabled' => false,
        'growthEnabled' => false,
    ]);
});

function bonusAwardCount(): int
{
    return AffiliateConversion::query()->whereNotNull('performance_bonus_key')->count();
}

describe('AwardPerformanceBonusesCommand', function (): void {
    test('dry run calculates without writing', function (): void {
        $exit = Artisan::call('affiliates:award-bonuses', ['--dry-run' => true]);

        expect($exit)->toBe(0)
            ->and(bonusAwardCount())->toBe(0)
            ->and(Artisan::output())->toContain('Calculated: 1');
    });

    test('awards calculated bonuses exactly once', function (): void {
        expect(Artisan::call('affiliates:award-bonuses'))->toBe(0)
            ->and(bonusAwardCount())->toBe(1);

        expect(Artisan::call('affiliates:award-bonuses'))->toBe(0)
            ->and(bonusAwardCount())->toBe(1)
            ->and(Artisan::output())->toContain('Awarded: 0');
    });

    test('defers the entire mixed-currency ranking until approved rates are available', function (): void {
        config(['affiliates.currency.default' => 'USD']);
        (new ExchangeRateSettings(['base' => 'USD', 'rates' => ['MYR' => 4.7], 'history' => [now()->startOfMonth()->subMonth()->toDateString() => ['MYR' => 4.7]]]))->save();

        $other = Affiliate::create([
            'code' => 'BONUSCMD-MYR-' . uniqid(),
            'name' => 'Mixed Currency Affiliate',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage,
            'commission_rate' => 1000,
            'currency' => 'MYR',
        ]);

        AffiliateConversion::create([
            'affiliate_id' => $other->id,
            'affiliate_code' => $other->code,
            'order_reference' => 'BONUSCMD-MYR-ORDER-' . uniqid(),
            'subtotal_minor' => 470000,
            'total_minor' => 470000,
            'value_minor' => 470000,
            'commission_minor' => 1000,
            'commission_currency' => 'MYR',
            'status' => ApprovedConversion::class,
            'occurred_at' => now()->startOfMonth()->subMonth()->addDay(),
        ]);

        expect(Artisan::call('affiliates:award-bonuses', ['--type' => 'top_performer']))->toBe(1)
            ->and(bonusAwardCount())->toBe(0)
            ->and(Artisan::output())->toContain('approved financial valuation unavailable');

        app()->instance(FinancialRevenueRateProvider::class, new class implements FinancialRevenueRateProvider
        {
            public function rate(string $from, string $to, DateTimeInterface $asOf, ?RecordReference $owner): ?string
            {
                return $from === 'MYR' && $to === 'USD' ? '0.2127659574468085106382978723404255' : null;
            }
        });

        expect(Artisan::call('affiliates:award-bonuses', ['--type' => 'top_performer']))->toBe(0)
            ->and(bonusAwardCount())->toBe(1)
            ->and(AffiliateConversion::query()->whereNotNull('performance_bonus_key')->firstOrFail()->affiliate_id)->toBe($other->id);

        expect(Artisan::call('affiliates:award-bonuses', ['--type' => 'top_performer']))->toBe(0)
            ->and(bonusAwardCount())->toBe(1);

        AffiliateConversion::query()->where('affiliate_id', $this->affiliate->id)->whereNull('performance_bonus_key')->update(['value_minor' => 200000]);

        expect(Artisan::call('affiliates:award-bonuses', ['--type' => 'top_performer']))->toBe(0)
            ->and(bonusAwardCount())->toBe(1)
            ->and(AffiliateConversion::query()->whereNotNull('performance_bonus_key')->sole()->affiliate_id)->toBe($other->id);
    });

    test('type filter restricts calculation', function (): void {
        $exit = Artisan::call('affiliates:award-bonuses', ['--dry-run' => true, '--type' => 'recruitment']);

        expect($exit)->toBe(0)
            ->and(Artisan::output())->toContain('Calculated: 0');
    });

    test('rejects an invalid month', function (): void {
        expect(Artisan::call('affiliates:award-bonuses', ['--month' => '2026-13']))->toBe(1)
            ->and(bonusAwardCount())->toBe(0);
    });

    test('rejects an invalid type', function (): void {
        expect(Artisan::call('affiliates:award-bonuses', ['--type' => 'product']))->toBe(1)
            ->and(Artisan::call('affiliates:award-bonuses', ['--type' => 'nope']))->toBe(1)
            ->and(bonusAwardCount())->toBe(0);
    });
});

test('rejects posting open months while allowing a provisional preview', function (): void {
    $month = now()->format('Y-m');

    AffiliateConversion::query()->where('affiliate_id', $this->affiliate->id)->update(['occurred_at' => now()]);

    expect(Artisan::call('affiliates:award-bonuses', ['--month' => $month]))->toBe(1)
        ->and(bonusAwardCount())->toBe(0)
        ->and(Artisan::output())->toContain('closed month')
        ->and(Artisan::call('affiliates:award-bonuses', ['--month' => $month, '--dry-run' => true]))->toBe(0)
        ->and(bonusAwardCount())->toBe(0);
});
