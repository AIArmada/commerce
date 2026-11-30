<?php

declare(strict_types=1);

namespace AIArmada\Tax\Countries\Systems;

use AIArmada\Addressing\Geography\UnitedStates\UnitedStatesGeographyProvider;
use AIArmada\Tax\Countries\DataCountryTaxSystem;
use AIArmada\Tax\Data\CountryTaxPresetData;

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

    protected function buildPreset(): CountryTaxPresetData
    {
        $preset = parent::buildPreset();
        $zones = [];

        foreach ((new UnitedStatesGeographyProvider)->stateSeedData()->states as $definition) {
            $state = $definition['code'];

            if (in_array($state, ['AS', 'GU', 'MP', 'PR', 'UM', 'VI'], true)) {
                continue;
            }

            $zones[] = [
                'code' => 'US-' . $state,
                'name' => 'United States — ' . $definition['name'],
                'jurisdiction_level' => 'state',
                'country_code' => 'US',
                'state_code' => $state,
                'priority' => 20,
            ];
        }

        return new CountryTaxPresetData('US', $preset->classes, [...$preset->zones, ...$zones], []);
    }
}
