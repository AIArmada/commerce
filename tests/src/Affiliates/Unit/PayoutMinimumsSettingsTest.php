<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Payouts\Api\PayoutSettingsAdministration;
use AIArmada\Affiliates\Settings\AffiliatePayoutSettings;
use AIArmada\Affiliates\Support\PayoutMinimums;
use Illuminate\Support\Facades\Artisan;

function seedAffiliatePayoutSettings(int $minimumAmount, array $map): void
{
    $settings = new AffiliatePayoutSettings([
        'minimumAmount' => $minimumAmount,
        'minimumAmountsByCurrency' => $map,
    ]);
    $settings->save();
}

describe('PayoutMinimums settings', function (): void {
    beforeEach(function (): void {
        Artisan::call('settings:clear-cache');
    });

    it('ships migration defaults through the normal migrate flow', function (): void {
        $settings = app(AffiliatePayoutSettings::class);

        expect($settings->minimumAmount)->toBe(5000)
            ->and($settings->minimumAmountsByCurrency)->toBe([])
            ->and(AffiliatePayoutSettings::group())->toBe('affiliate-payouts');
    });

    it('falls back to config when settings cannot load', function (): void {
        config([
            'affiliates.payouts.minimum_amount' => 5000,
            'affiliates.payouts.minimum_amounts_by_currency' => ['USD' => 10000],
        ]);

        $unloadable = (new ReflectionClass(AffiliatePayoutSettings::class))->newInstanceWithoutConstructor();
        app()->instance(AffiliatePayoutSettings::class, $unloadable);

        expect(PayoutMinimums::forCurrency('USD'))->toBe(10000)
            ->and(PayoutMinimums::forCurrency('MYR'))->toBe(5000);
    });

    it('persists normalized minimums through the public settings API', function (): void {
        $dropped = app(PayoutSettingsAdministration::class)->execute([
            'minimum_amount' => 7000,
            'minimum_amounts_by_currency' => [' usd ' => 20000, 'XX' => 500, 'MYR' => -1],
        ]);

        expect($dropped)->toBe(['XX', 'MYR'])
            ->and(PayoutMinimums::forCurrency('USD'))->toBe(20000)
            ->and(PayoutMinimums::forCurrency('MYR'))->toBe(7000);
    });

    it('prefers settings values once saved', function (): void {
        config([
            'affiliates.payouts.minimum_amount' => 5000,
            'affiliates.payouts.minimum_amounts_by_currency' => ['USD' => 10000],
        ]);
        seedAffiliatePayoutSettings(7000, ['USD' => 20000]);

        expect(PayoutMinimums::forCurrency('USD'))->toBe(20000)
            ->and(PayoutMinimums::forCurrency('usd'))->toBe(20000)
            ->and(PayoutMinimums::forCurrency('MYR'))->toBe(7000);
    });
});
