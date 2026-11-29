<?php

declare(strict_types=1);

namespace AIArmada\Tax\Countries\Systems;

use AIArmada\Tax\Countries\DataCountryTaxSystem;
use AIArmada\Tax\Data\CountryTaxPresetData;
use AIArmada\Tax\Enums\ZoneType;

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
            'rates' => ['standard' => 800, 'reduced' => 600, 'zero' => 0, 'exempt' => 0],
        ]);
    }

    public function preset(): CountryTaxPresetData
    {
        $preset = parent::preset();
        $zones = $preset->zones;
        $rates = $preset->rates;
        $zones[] = [
            'code' => 'MY-FREE-ZONE',
            'name' => 'Malaysia Designated Area',
            'type' => ZoneType::Postcode,
            'countries' => ['MY'],
            'postcodes' => ['07000', '87000-87999', '86800'],
            'priority' => 50,
        ];

        foreach ($preset->classes as $class) {
            $rates[] = [
                'zone_code' => 'MY-FREE-ZONE',
                'tax_class' => $class['slug'],
                'name' => 'Designated Area',
                'rate' => 0,
                'is_shipping' => false,
            ];
        }

        return new CountryTaxPresetData('MY', $preset->classes, $zones, $rates);
    }
}
