<?php

declare(strict_types=1);

namespace AIArmada\Tax\Countries\Systems;

use AIArmada\Tax\Countries\DataCountryTaxSystem;
use AIArmada\Tax\Data\CountryTaxPresetData;
use AIArmada\Tax\Data\CountryTaxRateData;
use AIArmada\Tax\Data\CountryTaxZoneData;

final class MalaysiaTaxSystem extends DataCountryTaxSystem
{
    public function __construct()
    {
        parent::__construct('MY', [
            'name' => 'Malaysia SST',
            'type' => 'sst',
            'currency' => 'MYR',
            'tax_id_label' => 'SST / TIN',
            'prices_include_tax' => false,
            'shipping_taxable' => false,
            'rates' => ['standard' => 800, 'reduced' => 600, 'sales-5' => 500, 'sales-10' => 1000, 'zero' => 0, 'exempt' => 0],
        ]);
    }

    /**
     * @param  list<CountryTaxRateData>  $rates
     * @param  array<string, mixed>  $context
     * @return list<CountryTaxRateData>
     */
    public function filterRates(array $rates, CountryTaxZoneData $zone, array $context): array
    {
        if ($zone->code === 'MY-FREE-ZONE' && ($context['designated_area_exempt'] ?? false) === true) {
            return [];
        }

        return $rates;
    }

    protected function buildPreset(): CountryTaxPresetData
    {
        $preset = parent::buildPreset();
        $zones = $preset->zones;
        $rates = $preset->rates;
        $zones[] = [
            'code' => 'MY-FREE-ZONE',
            'name' => 'Malaysia Designated Area',
            'type' => 'postcode',
            'countries' => ['MY'],
            'postcodes' => ['07000-07100', '87000-87999', '26800', '86800'],
            'priority' => 50,
        ];

        foreach ($preset->rates as $rate) {
            $rates[] = array_replace($rate, ['zone_code' => 'MY-FREE-ZONE']);
        }

        return new CountryTaxPresetData('MY', $preset->classes, $zones, $rates);
    }
}
