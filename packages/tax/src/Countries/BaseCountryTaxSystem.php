<?php

declare(strict_types=1);

namespace AIArmada\Tax\Countries;

use AIArmada\Tax\Contracts\CountryTaxSystemInterface;
use AIArmada\Tax\Data\CountryTaxPresetData;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use Illuminate\Database\Eloquent\Collection;

abstract class BaseCountryTaxSystem implements CountryTaxSystemInterface
{
    public function validateTaxId(string $taxId): bool
    {
        return true;
    }

    /**
     * @param  Collection<int, TaxRate>  $rates
     * @param  array<string, mixed>  $context
     * @return Collection<int, TaxRate>
     */
    public function filterRates(Collection $rates, TaxZone $zone, array $context): Collection
    {
        return $rates;
    }

    public function preset(): ?CountryTaxPresetData
    {
        return null;
    }
}
