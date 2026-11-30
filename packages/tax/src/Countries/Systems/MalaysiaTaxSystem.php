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
            'country_code' => 'MY',
            'jurisdiction_level' => 'district',
            'area_references' => [
                ['source' => 'aiarmada_addressing_malaysia_v1', 'source_id' => 'my:state:wilayah-persekutuan-labuan'],
                ['source' => 'aiarmada_addressing_malaysia_v1', 'source_id' => 'my:district:kedah:langkawi'],
                ['source' => 'aiarmada_addressing_malaysia_v1', 'source_id' => 'my:subdistrict:district:pahang:rompin:tioman'],
                ['source' => 'aiarmada_addressing_malaysia_v1', 'source_id' => 'my:subdistrict:district:pahang:rompin:bandar-tioman'],
                ['source' => 'aiarmada_addressing_malaysia_v1', 'source_id' => 'my:subdistrict:district:pahang:rompin:pekan-tioman'],
                ['source' => 'aiarmada_addressing_malaysia_v1', 'source_id' => 'my:subdistrict:district:perak:manjung:pangkor'],
            ],
            'priority' => 50,
        ];

        foreach ($preset->rates as $rate) {
            $rates[] = array_replace($rate, ['zone_code' => 'MY-FREE-ZONE']);
        }

        return new CountryTaxPresetData('MY', $preset->classes, $zones, $rates);
    }
}
