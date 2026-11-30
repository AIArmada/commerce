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
     * Context eligibility flags (seller_country, is_b2b, customer_tax_id_verified,
     * eu_cross_border_relief_eligible, designated_area_exempt, supplier_tax_address,
     * india_domestic_supply_confirmed, tax_address and shipping_tax_class) must be supplied by trusted server-side workflows.
     * Never merge untrusted request input into this context.
     *
     * @param  list<CountryTaxRateData>  $rates
     * @param  array<string, mixed>  $context
     * @return list<CountryTaxRateData>
     */
    public function filterRates(array $rates, CountryTaxZoneData $zone, array $context): array;

    public function hasPreset(): bool;

    public function preset(): ?CountryTaxPresetData;
}
