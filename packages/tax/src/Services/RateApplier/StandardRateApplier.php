<?php

declare(strict_types=1);

namespace AIArmada\Tax\Services\RateApplier;

use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;
use OverflowException;

final class StandardRateApplier implements TaxRateApplierInterface
{
    private bool $roundPerRate;

    public function __construct(?bool $roundPerRate = null)
    {
        $this->roundPerRate = $roundPerRate ?? (bool) config('tax.defaults.round_per_rate', true);
    }

    public function apply(int $amountInCents, Collection $rates, bool $pricesIncludeTax): array
    {
        $breakdown = [];
        $totalTax = 0;
        $unroundedTax = BigRational::of(0);

        $nonCompoundRates = $rates->where('is_compound', false);
        $compoundRates = $rates->where('is_compound', true);

        $netAmount = BigRational::of($amountInCents);

        if ($pricesIncludeTax) {
            $multiplier = BigRational::of(1);

            foreach ($nonCompoundRates as $rate) {
                $multiplier = $multiplier->plus(BigRational::of((string) $rate->requiredRate())->dividedBy(10000));
            }

            foreach ($compoundRates as $rate) {
                $multiplier = $multiplier->multipliedBy(BigRational::of(1)->plus(BigRational::of((string) $rate->requiredRate())->dividedBy(10000)));
            }

            $netAmount = $netAmount->dividedBy($multiplier);
        }

        foreach ($nonCompoundRates->concat($compoundRates) as $rate) {
            $base = $rate->is_compound
                ? $netAmount->plus($this->roundPerRate && ! $pricesIncludeTax ? $totalTax : $unroundedTax)
                : $netAmount;

            $rateValue = $rate->requiredRate();
            $rawTax = $base->multipliedBy(BigRational::of((string) $rateValue)->dividedBy(10000));
            $unroundedTax = $unroundedTax->plus($rawTax);

            $taxAmount = $this->roundPerRate
                ? $rawTax->toScale(0, RoundingMode::HalfUp)->toInt()
                : $unroundedTax->toScale(0, RoundingMode::HalfUp)->toInt() - $totalTax;

            if ($pricesIncludeTax) {
                $remaining = $amountInCents - $totalTax;
                $taxAmount = $amountInCents >= 0
                    ? min($taxAmount, $remaining)
                    : max($taxAmount, $remaining);
            }

            if (($taxAmount > 0 && $totalTax > PHP_INT_MAX - $taxAmount)
                || ($taxAmount < 0 && $totalTax < PHP_INT_MIN - $taxAmount)) {
                throw new OverflowException('The total tax exceeds the supported integer range.');
            }

            $totalTax += $taxAmount;
            $breakdown[] = [
                'name' => $rate->name,
                'rate' => $rateValue,
                'amount' => $taxAmount,
                'is_compound' => $rate->is_compound,
            ];
        }

        return [
            'total' => $totalTax,
            'primary_rate' => $rates->first(),
            'breakdown' => $breakdown,
        ];
    }
}
