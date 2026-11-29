<?php

declare(strict_types=1);

namespace AIArmada\Tax\Contracts;

use AIArmada\Tax\Data\CountryTaxPresetData;
use AIArmada\Tax\Data\CountryTaxRateData;
use AIArmada\Tax\Data\CountryTaxZoneData;
use AIArmada\Tax\Data\TaxSystemType;

interface CountryTaxSystemInterface
{
    public function countryCode(): string;

    public function name(): string;

    public function type(): TaxSystemType;

    public function currency(): string;

    public function taxIdLabel(): string;

    public function pricesIncludeTax(): bool;

    public function shippingTaxable(): bool;

    public function validateTaxId(string $taxId): bool;

    /**
     * @param  list<CountryTaxRateData>  $rates
     * @param  array<string, mixed>  $context
     * @return list<CountryTaxRateData>
     */
    public function filterRates(array $rates, CountryTaxZoneData $zone, array $context): array;

    public function preset(): ?CountryTaxPresetData;
}
