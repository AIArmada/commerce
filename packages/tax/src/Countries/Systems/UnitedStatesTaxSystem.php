<?php

declare(strict_types=1);

namespace AIArmada\Tax\Countries\Systems;

use AIArmada\Tax\Countries\DataCountryTaxSystem;
use AIArmada\Tax\Data\CountryTaxPresetData;
use AIArmada\Tax\Enums\ZoneType;

final class UnitedStatesTaxSystem extends DataCountryTaxSystem
{
    public function __construct()
    {
        parent::__construct('US', [
            'name' => 'United States Sales Tax',
            'type' => 'sales_tax',
            'currency' => 'USD',
            'tax_id_label' => 'Tax ID',
            'prices_include_tax' => false,
            'shipping_taxable' => false,
            'rates' => ['standard' => 0],
        ]);
    }

    public function preset(): CountryTaxPresetData
    {
        $preset = parent::preset();
        $zones = [];

        foreach (explode(' ', 'AL AK AZ AR CA CO CT DE FL GA HI ID IL IN IA KS KY LA ME MD MA MI MN MS MO MT NE NV NH NJ NM NY NC ND OH OK OR PA RI SC SD TN TX UT VT VA WA WV WI WY DC') as $state) {
            $zones[] = [
                'code' => 'US-' . $state,
                'name' => 'United States — ' . $state,
                'type' => ZoneType::State,
                'countries' => ['US'],
                'states' => [$state],
                'priority' => 20,
            ];
        }

        return new CountryTaxPresetData('US', $preset->classes, [...$preset->zones, ...$zones], []);
    }
}
