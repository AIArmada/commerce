<?php

declare(strict_types=1);

namespace AIArmada\Tax\Countries;

use AIArmada\Tax\Contracts\CountryTaxSystemInterface;
use AIArmada\Tax\Data\CountryTaxPresetData;
use AIArmada\Tax\Data\CountryTaxRateData;
use AIArmada\Tax\Data\CountryTaxZoneData;

abstract class BaseCountryTaxSystem implements CountryTaxSystemInterface
{
    public function validateTaxId(string $taxId): bool
    {
        return true;
    }

    /**
     * @param  list<CountryTaxRateData>  $rates
     * @param  array<string, mixed>  $context
     * @return list<CountryTaxRateData>
     */
    public function filterRates(array $rates, CountryTaxZoneData $zone, array $context): array
    {
        return $rates;
    }

    public function hasPreset(): bool
    {
        return false;
    }

    public function preset(): ?CountryTaxPresetData
    {
        return null;
    }
}
