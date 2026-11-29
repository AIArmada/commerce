<?php

declare(strict_types=1);

namespace AIArmada\Tax\Contracts;

use AIArmada\Tax\Data\CountryTaxPresetData;
use AIArmada\Tax\Enums\TaxSystemType;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use Illuminate\Database\Eloquent\Collection;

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
     * @param  Collection<int, TaxRate>  $rates
     * @param  array<string, mixed>  $context
     * @return Collection<int, TaxRate>
     */
    public function filterRates(Collection $rates, TaxZone $zone, array $context): Collection;

    public function preset(): ?CountryTaxPresetData;
}
