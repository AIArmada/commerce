<?php

declare(strict_types=1);

namespace AIArmada\Tax\Services\RateApplier;

use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

final class GrossRateApplier implements TaxRateApplierInterface
{
    public function apply(int $amountInCents, Collection $rates, bool $pricesIncludeTax): array
    {
        $rate = $rates->first();

        if ($rates->count() !== 1 || $rate === null || $rate->is_compound || $rate->requiredRate() >= 10000) {
            throw new InvalidArgumentException('Gross-base tax requires exactly one non-compound rate below 100 percent.');
        }

        $fraction = BigRational::of((string) $rate->requiredRate())->dividedBy(10000);
        $tax = $fraction->multipliedBy($amountInCents);

        if (! $pricesIncludeTax) {
            $tax = $tax->dividedBy(BigRational::of(1)->minus($fraction));
        }

        $taxAmount = $tax->toScale(0, RoundingMode::HalfUp)->toInt();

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
