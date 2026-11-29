<?php

declare(strict_types=1);

namespace AIArmada\Tax\Countries\Systems;

use AIArmada\Tax\Countries\DataCountryTaxSystem;
use AIArmada\Tax\Data\CountryTaxPresetData;
use AIArmada\Tax\Enums\ZoneType;

final class CanadaTaxSystem extends DataCountryTaxSystem
{
    public function __construct()
    {
        parent::__construct('CA', [
            'name' => 'Canada GST/HST/PST',
            'type' => 'gst',
            'currency' => 'CAD',
            'tax_id_label' => 'GST/HST Account',
            'prices_include_tax' => false,
            'shipping_taxable' => true,
            'rates' => ['standard' => 500, 'zero' => 0, 'exempt' => 0],
        ]);
    }

    public function preset(): CountryTaxPresetData
    {
        $preset = parent::preset();
        $zones = $preset->zones;
        $rates = $preset->rates;

        $provinces = [
            'AB' => ['GST' => 500],
            'BC' => ['GST' => 500, 'PST' => 700],
            'MB' => ['GST' => 500, 'RST' => 700],
            'NB' => ['HST' => 1500],
            'NL' => ['HST' => 1500],
            'NS' => ['HST' => 1400],
            'NT' => ['GST' => 500],
            'NU' => ['GST' => 500],
            'ON' => ['HST' => 1300],
            'PE' => ['HST' => 1500],
            'QC' => ['GST' => 500, 'QST' => 997.5],
            'SK' => ['GST' => 500, 'PST' => 600],
            'YT' => ['GST' => 500],
        ];

        foreach ($provinces as $province => $taxes) {
            $code = 'CA-' . $province;
            $zones[] = [
                'code' => $code,
                'name' => 'Canada — ' . $province,
                'type' => ZoneType::State,
                'countries' => ['CA'],
                'states' => [$province],
                'priority' => 20,
            ];

            foreach ($taxes as $name => $rate) {
                $rates[] = ['zone_code' => $code, 'tax_class' => 'standard', 'name' => $name, 'rate' => $rate, 'is_shipping' => true];
            }

            foreach (['zero', 'exempt'] as $slug) {
                $rates[] = ['zone_code' => $code, 'tax_class' => $slug, 'name' => ucfirst($slug), 'rate' => 0, 'is_shipping' => false];
            }
        }

        return new CountryTaxPresetData('CA', $preset->classes, $zones, $rates);
    }
}
