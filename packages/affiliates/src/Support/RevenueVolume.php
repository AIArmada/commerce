<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Support;

use AIArmada\Affiliates\Contracts\FinancialRevenueRateProvider;
use AIArmada\Affiliates\Exceptions\FinancialValuationUnavailable;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\CurrencyMinorMath;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\MoneyNormalizer;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Brick\Math\BigInteger;
use Brick\Math\Exception\IntegerOverflowException;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use stdClass;

final class RevenueVolume
{
    /**
     * Fold grouped aggregate rows into per-currency minor-unit totals.
     *
     * @param  Collection<int, stdClass>  $rows
     * @return array<string, int>
     */
    public static function foldRows(Collection $rows, string $fallback, string $currencyKey = 'currency', string $amountKey = 'total'): array
    {
        $byCurrency = [];

        foreach ($rows as $row) {
            $code = $row->{$currencyKey} ?? null;
            $amount = $row->{$amountKey} ?? 0;

            if (! is_string($code) || mb_trim($code) === '') {
                $code = $fallback;
            } else {
                $code = mb_strtoupper(mb_trim($code));
            }

            $byCurrency[$code] = self::addMinor($byCurrency[$code] ?? 0, $amount);
        }

        return $byCurrency;
    }

    /** @param  array<string, int>  $byCurrency */
    public static function measurableIn(array $byCurrency, string $reference, ?DateTimeInterface $asOf = null): int
    {
        $asOf ??= CarbonImmutable::now();
        $total = BigInteger::zero();

        foreach ($byCurrency as $currency => $amount) {
            $total = $total->plus(self::convert($amount, $currency, $reference, $asOf));
        }

        try {
            return $total->toInt();
        } catch (IntegerOverflowException) {
            throw new FinancialValuationUnavailable('Financial revenue total exceeds the supported integer range.');
        }
    }

    public static function addMinor(mixed $left, mixed $right): int
    {
        try {
            return MoneyNormalizer::addMinor($left, $right);
        } catch (IntegerOverflowException | InvalidArgumentException $exception) {
            throw new FinancialValuationUnavailable('Financial revenue aggregate is not representable.', previous: $exception);
        }
    }

    public static function convert(int $amount, string $from, string $to, DateTimeInterface $asOf): int
    {
        return self::convertWithRate($amount, $from, $to, $asOf)['minor'];
    }

    /**
     * @return array{minor: int, rate: string}
     */
    public static function convertWithRate(int $amount, string $from, string $to, DateTimeInterface $asOf): array
    {
        $from = MoneyFormatter::normalizeCurrency($from);
        $to = MoneyFormatter::normalizeCurrency($to);

        if ($from === $to) {
            return ['minor' => $amount, 'rate' => '1'];
        }

        if (! app()->bound(FinancialRevenueRateProvider::class)) {
            throw new FinancialValuationUnavailable('Cross-currency financial revenue requires an approved rate provider.');
        }

        $rate = app(FinancialRevenueRateProvider::class)->rate($from, $to, $asOf, self::financialOwner());

        if ($rate === null || ! preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $rate)) {
            throw new FinancialValuationUnavailable("Financial valuation is unavailable for {$from}/{$to} at " . $asOf->format('Y-m-d H:i:sP'));
        }

        $converted = CurrencyMinorMath::convert($amount, $from, $to, $rate);

        if ($converted === null) {
            throw new FinancialValuationUnavailable("Financial valuation is unavailable for {$from}/{$to} at " . $asOf->format('Y-m-d H:i:sP'));
        }

        return ['minor' => $converted, 'rate' => $rate];
    }

    private static function financialOwner(): ?RecordReference
    {
        $config = OwnerScopeConfigFactory::fromConfig('affiliates.owner');

        if (! $config->enabled) {
            return null;
        }

        $owner = OwnerContext::resolveConfigured($config);

        if ($owner === null) {
            if (! OwnerContext::isExplicitGlobal()) {
                throw new FinancialValuationUnavailable('Financial valuation requires an explicit owner scope.');
            }

            return null;
        }

        $id = $owner->getKey();

        if ((! is_string($id) && ! is_int($id)) || (string) $id === '') {
            throw new FinancialValuationUnavailable('Financial valuation requires a valid owner identity.');
        }

        return new RecordReference($owner->getMorphClass(), (string) $id);
    }

    public static function default(): string
    {
        return mb_strtoupper((string) config('affiliates.currency.default', 'MYR'));
    }
}
