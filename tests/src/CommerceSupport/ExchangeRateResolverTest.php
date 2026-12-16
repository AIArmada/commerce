<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\ExchangeRateResolver;

describe('ExchangeRateResolver', function (): void {
    it('returns identity for the same currency', function (): void {
        expect(ExchangeRateResolver::rate('USD', [], [], 'MYR', 'MYR'))->toBe(1.0);
    });

    it('implies 1.0 for the unlisted base', function (): void {
        expect(ExchangeRateResolver::rate('USD', ['MYR' => 4.7], [], 'USD', 'MYR'))->toBe(4.7)
            ->and(ExchangeRateResolver::rate('USD', ['MYR' => 4.7], [], 'MYR', 'USD'))->toBe(1 / 4.7);
    });

    it('converts across two listed currencies', function (): void {
        expect(ExchangeRateResolver::rate('USD', ['MYR' => 4.0, 'SGD' => 2.0], [], 'MYR', 'SGD'))->toBe(0.5);
    });

    it('is case-insensitive on codes', function (): void {
        expect(ExchangeRateResolver::rate('usd', ['myr' => 4.0], [], 'usd', 'myr'))->toBe(4.0);
    });

    it('returns null for unknown, zero, and negative rates', function (): void {
        expect(ExchangeRateResolver::rate('USD', [], [], 'USD', 'MYR'))->toBeNull()
            ->and(ExchangeRateResolver::rate('USD', ['MYR' => 0], [], 'USD', 'MYR'))->toBeNull()
            ->and(ExchangeRateResolver::rate('USD', ['MYR' => -1], [], 'USD', 'MYR'))->toBeNull()
            ->and(ExchangeRateResolver::rate('USD', ['MYR' => 'nonsense'], [], 'USD', 'MYR'))->toBeNull();
    });

    it('rejects non-finite rates and unrepresentable cross rates', function (): void {
        expect(ExchangeRateResolver::rate('USD', ['MYR' => INF], [], 'USD', 'MYR'))->toBeNull()
            ->and(ExchangeRateResolver::rate('USD', ['MYR' => '1e999'], [], 'USD', 'MYR'))->toBeNull()
            ->and(ExchangeRateResolver::rate('USD', ['MYR' => 1e-300, 'SGD' => 1e300], [], 'MYR', 'SGD'))->toBeNull()
            ->and(ExchangeRateResolver::rate('USD', ['MYR' => 1e-300, 'SGD' => 1e300], [], 'SGD', 'MYR'))->toBeNull();
    });

    it('overlays history snapshots on or before the as-of date', function (): void {
        $history = [
            '2026-01-01' => ['MYR' => 4.0],
            '2026-06-01' => ['MYR' => 5.0],
        ];

        expect(ExchangeRateResolver::rate('USD', ['MYR' => 6.0], $history, 'USD', 'MYR', new DateTimeImmutable('2026-03-01')))->toBe(4.0)
            ->and(ExchangeRateResolver::rate('USD', ['MYR' => 6.0], $history, 'USD', 'MYR', new DateTimeImmutable('2026-09-01')))->toBe(5.0)
            ->and(ExchangeRateResolver::rate('USD', ['MYR' => 6.0], $history, 'USD', 'MYR'))->toBe(6.0);
    });
});

it('never seeds historical requests with current rates and normalizes partial snapshots', function (): void {
    $history = [
        '2026-01-01' => ['MYR' => 4.0],
        '2026-02-01' => ['myr' => 5.0],
        '2026-03-01' => ['MYR' => 0],
    ];

    expect(ExchangeRateResolver::rate('USD', ['MYR' => 6.0], $history, 'USD', 'MYR', new DateTimeImmutable('2025-12-31')))->toBeNull()
        ->and(ExchangeRateResolver::rate('USD', ['JPY' => 150], $history, 'MYR', 'JPY', new DateTimeImmutable('2026-02-01')))->toBeNull()
        ->and(ExchangeRateResolver::rate('USD', ['MYR' => 99.0], $history, 'USD', 'MYR', new DateTimeImmutable('2026-02-01')))->toBe(5.0)
        ->and(ExchangeRateResolver::rate('USD', ['MYR' => 6.0], $history, 'USD', 'MYR', new DateTimeImmutable('2026-03-01')))->toBeNull();
});
