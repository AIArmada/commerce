<?php

declare(strict_types=1);

use AIArmada\Cashier\Cashier;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use AIArmada\Commerce\Tests\Cashier\Fixtures\User;
use Akaunting\Money\Money;

uses(CashierTestCase::class);

describe('Cashier Static Methods Full Coverage', function (): void {
    afterEach(function (): void {
        Cashier::restoreOctaneDefaults();
    });

    describe('deactivatePastDue', function (): void {
        it('sets deactivatePastDue to true by default', function (): void {
            Cashier::$deactivatePastDue = false;

            Cashier::deactivatePastDue();

            expect(Cashier::$deactivatePastDue)->toBeTrue();
        });
    });

    describe('deactivateIncomplete', function (): void {
        it('sets deactivateIncomplete to true by default', function (): void {
            Cashier::$deactivateIncomplete = false;

            Cashier::deactivateIncomplete();

            expect(Cashier::$deactivateIncomplete)->toBeTrue();
        });
    });

    describe('defaultCurrency', function (): void {
        it('returns configured default currency', function (): void {
            config(['cashier.currency' => 'EUR']);

            expect(Cashier::defaultCurrency())->toBe('EUR');
        });

        it('returns USD as default when not configured', function (): void {
            $cashierConfig = config('cashier', []);
            unset($cashierConfig['currency']);

            config(['cashier' => $cashierConfig]);

            expect(Cashier::defaultCurrency())->toBe('USD');
        });
    });

    describe('defaultGateway', function (): void {
        it('returns configured default gateway', function (): void {
            config(['cashier.default' => 'chip']);

            expect(Cashier::defaultGateway())->toBe('chip');
        });
    });

    describe('availableGateways', function (): void {
        it('returns array of gateway names', function (): void {
            config([
                'cashier.gateways' => [
                    'stripe' => ['driver' => 'stripe'],
                    'chip' => ['driver' => 'chip'],
                ],
            ]);

            $gateways = Cashier::availableGateways();

            expect($gateways)->toBe(['stripe', 'chip'])
                ->and(Cashier::supportedGateways())->toBe($gateways);
        });

        it('returns empty array when no gateways configured', function (): void {
            config(['cashier.gateways' => []]);

            $gateways = Cashier::availableGateways();

            expect($gateways)->toBe([]);
        });
    });

    describe('formatAmount', function (): void {
        it('passes raw amount, currency and locale to the custom formatter', function (): void {
            $calls = [];
            Cashier::formatCurrencyUsing(function ($amount, $currency, $locale) use (&$calls): string {
                $calls[] = [$amount, $currency, $locale];

                return 'custom-output';
            });

            expect(Cashier::formatAmount(2500, 'eur', 'de_DE'))->toBe('custom-output')
                ->and(Cashier::formatAmount(1000))->toBe('custom-output')
                ->and($calls)->toBe([[2500, 'eur', 'de_DE'], [1000, null, null]]);
        });

        it('honors the configured default currency, explicit currency and locale fallback', function (): void {
            Cashier::formatCurrencyUsing(null);

            $previousLocale = Money::getLocale();

            try {
                config(['cashier.currency' => 'MYR', 'cashier.locale' => 'en_US']);

                expect(Cashier::formatAmount(1000))->toBe('RM10.00')
                    ->and(Money::getLocale())->toBe('en_US');

                config(['cashier.currency' => 'USD']);

                expect(Cashier::formatAmount(1000, 'myr', 'de_DE'))->toBe('RM10.00')
                    ->and(Money::getLocale())->toBe('de_DE');

                $cashierConfig = config('cashier', []);
                unset($cashierConfig['locale']);
                config(['cashier' => $cashierConfig, 'app.locale' => 'en']);

                expect(Cashier::formatAmount(1000, 'MYR'))->toBe('RM10.00')
                    ->and(Money::getLocale())->toBe('en');
            } finally {
                Money::setLocale($previousLocale);
            }
        });
    });

    describe('Octane defaults', function (): void {
        it('restores boot-time static configuration between requests', function (): void {
            Cashier::useCustomerModel('App\\Models\\Customer');
            Cashier::deactivatePastDue(false);
            Cashier::deactivateIncomplete(false);
            Cashier::formatCurrencyUsing(fn ($amount, $currency, $locale) => 'mutated');

            Cashier::restoreOctaneDefaults();

            expect(Cashier::$customerModel)->toBe(User::class)
                ->and(config('cashier.models.billable'))->toBe(User::class)
                ->and(Cashier::$deactivatePastDue)->toBeTrue()
                ->and(Cashier::$deactivateIncomplete)->toBeTrue()
                ->and(Cashier::formatAmount(1000, 'USD', 'en_US'))->not->toBe('mutated');
        });
    });
});
