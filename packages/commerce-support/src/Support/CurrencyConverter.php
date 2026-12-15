<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Support;

use AIArmada\CommerceSupport\Contracts\ExchangeRateProvider;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\Exception\IntegerOverflowException;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Reporting-only currency conversion in integer minor units.
 *
 * Converted totals are approximations for display and aggregation; they must
 * never drive balances, payouts, or any other money movement. Totals refuse
 * partial conversion: when any leg lacks a rate the whole total is null so
 * callers show a per-currency breakdown instead of a misleading number.
 */
final class CurrencyConverter
{
    public function __construct(private readonly ExchangeRateProvider $rates) {}

    public function baseCurrency(): string
    {
        return $this->rates->baseCurrency();
    }

    public function convertMinor(int $amountMinor, string $from, string $to, ?DateTimeInterface $asOf = null): ?int
    {
        $from = MoneyFormatter::normalizeCurrency($from);
        $to = MoneyFormatter::normalizeCurrency($to);

        if ($from === $to) {
            return $amountMinor;
        }

        $rate = $this->rates->rate($from, $to, $asOf);

        return $rate === null ? null : self::convertAtRate($amountMinor, $from, $to, $rate);
    }

    public static function convertAtRate(int $amountMinor, string $from, string $to, float $rate): ?int
    {
        if (! is_finite($rate) || $rate <= 0) {
            return null;
        }

        $from = MoneyFormatter::normalizeCurrency($from);
        $to = MoneyFormatter::normalizeCurrency($to);

        if ($from === $to) {
            return $amountMinor;
        }

        $sourcePrecision = MoneyFormatter::precisionFor($from);
        $targetPrecision = MoneyFormatter::precisionFor($to);
        $amount = BigDecimal::ofUnscaledValue($amountMinor, $sourcePrecision);

        try {
            return $amount->multipliedBy((string) $rate)
                ->toScale($targetPrecision, RoundingMode::HalfUp)
                ->getUnscaledValue()
                ->toInt();
        } catch (IntegerOverflowException) {
            return null;
        }
    }

    /**
     * Provenance label for a converted total: which currency, which rate
     * date, and which provider produced the rates.
     *
     * @return array{currency: string, as_of: string, source: string}
     */
    public function conversionDisclosure(string $currency, ?DateTimeInterface $asOf = null): array
    {
        return [
            'currency' => mb_strtoupper($currency),
            'as_of' => ($asOf ?? new DateTimeImmutable)->format('Y-m-d'),
            'source' => class_basename($this->rates),
        ];
    }

    /**
     * @param  array<string, int>  $amountsByCurrency
     */
    public function totalMinor(array $amountsByCurrency, ?string $to = null, ?DateTimeInterface $asOf = null): ?int
    {
        $to ??= $this->baseCurrency();
        $total = BigInteger::zero();

        foreach ($amountsByCurrency as $currency => $amountMinor) {
            $converted = $this->convertMinor((int) $amountMinor, (string) $currency, $to, $asOf);

            if ($converted === null) {
                return null;
            }

            $total = $total->plus($converted);
        }

        try {
            return $total->toInt();
        } catch (IntegerOverflowException) {
            return null;
        }
    }
}
