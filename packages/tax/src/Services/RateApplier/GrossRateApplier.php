<?php

declare(strict_types=1);

namespace AIArmada\Tax\Services\RateApplier;

use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

final class GrossRateApplier implements TaxRateApplierInterface
{
    public function apply(int $amountInCents, Collection $rates, bool $pricesIncludeTax): array
    {
        $rate = $rates->first();

        if ($rates->count() !== 1 || $rate === null || $rate->is_compound || $rate->getRateDecimal() >= 1) {
            throw new InvalidArgumentException('Gross-base tax requires exactly one non-compound rate below 100 percent.');
        }

        $fraction = $rate->getRateDecimal();
        $taxAmount = (int) round($pricesIncludeTax
            ? $amountInCents * $fraction
            : $amountInCents * $fraction / (1 - $fraction));

        return [
            'total' => $taxAmount,
            'primary_rate' => $rate,
            'breakdown' => [[
                'name' => $rate->name,
                'rate' => $rate->requiredRate(),
                'amount' => $taxAmount,
                'is_compound' => false,
            ]],
        ];
    }
}
