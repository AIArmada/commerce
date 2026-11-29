<?php

declare(strict_types=1);

namespace AIArmada\Tax\Countries\Systems;

use AIArmada\Tax\Countries\DataCountryTaxSystem;
use AIArmada\Tax\Data\CountryTaxRateData;
use AIArmada\Tax\Data\CountryTaxZoneData;

final class EuCountryTaxSystem extends DataCountryTaxSystem
{
    private const array MEMBERS = ['AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE'];

    /**
     * @param  list<CountryTaxRateData>  $rates
     * @param  array<string, mixed>  $context
     * @return list<CountryTaxRateData>
     */
    public function filterRates(array $rates, CountryTaxZoneData $zone, array $context): array
    {
        $seller = $context['seller_country'] ?? config('tax.countries.seller_country');
        $taxId = $context['customer_tax_id'] ?? null;
        $buyer = $this->countryCode();

        if (! is_string($seller) || ! is_string($taxId) || ($context['is_b2b'] ?? false) !== true
            || ($context['customer_tax_id_verified'] ?? false) !== true
            || ($context['eu_cross_border_relief_eligible'] ?? false) !== true) {
            return $rates;
        }

        $seller = mb_strtoupper(mb_trim($seller));

        if ($seller === $buyer || ! in_array($seller, self::MEMBERS, true) || ! $this->validateTaxId($taxId)
            || ($zone->countries !== [] && ! in_array($buyer, array_map('mb_strtoupper', $zone->countries), true))) {
            return $rates;
        }

        return [];
    }
}
