<?php

declare(strict_types=1);

namespace AIArmada\Tax\Countries\Systems;

use AIArmada\Addressing\Geography\UnitedStates\UnitedStatesGeographyProvider;
use AIArmada\Tax\Countries\DataCountryTaxSystem;
use AIArmada\Tax\Data\CountryTaxPresetData;
use InvalidArgumentException;

final class UnitedStatesTaxSystem extends DataCountryTaxSystem
{
    /** @var array<string, int|float> */
    private const array STATE_RATES = [
        'AK' => 0,
        'AL' => 400,
        'AR' => 650,
        'AZ' => 560,
        'CA' => 725,
        'CO' => 290,
        'CT' => 635,
        'DC' => 600,
        'DE' => 0,
        'FL' => 600,
        'GA' => 400,
        'HI' => 400,
        'IA' => 600,
        'ID' => 600,
        'IL' => 625,
        'IN' => 700,
        'KS' => 650,
        'KY' => 600,
        'LA' => 500,
        'MA' => 625,
        'MD' => 600,
        'ME' => 550,
        'MI' => 600,
        'MN' => 687.5,
        'MO' => 422.5,
        'MS' => 700,
        'MT' => 0,
        'NC' => 475,
        'ND' => 500,
        'NE' => 550,
        'NH' => 0,
        'NJ' => 662.5,
        'NM' => 487.5,
        'NV' => 685,
        'NY' => 400,
        'OH' => 575,
        'OK' => 450,
        'OR' => 0,
        'PA' => 600,
        'RI' => 700,
        'SC' => 600,
        'SD' => 420,
        'TN' => 700,
        'TX' => 625,
        'UT' => 485,
        'VA' => 430,
        'VT' => 600,
        'WA' => 650,
        'WI' => 500,
        'WV' => 600,
        'WY' => 400,
    ];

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
        $rates = [];
        $classes = [...$preset->classes, ['slug' => 'state-baseline', 'name' => 'State tax baseline (explicit selection)', 'position' => 1, 'is_default' => false]];

        foreach ((new UnitedStatesGeographyProvider)->stateSeedData()->states as $definition) {
            $state = $definition['code'];

            if (in_array($state, ['AS', 'GU', 'MP', 'PR', 'UM', 'VI'], true)) {
                continue;
            }

            if (! array_key_exists($state, self::STATE_RATES)) {
                throw new InvalidArgumentException('Missing reviewed sales tax baseline for US state ' . $state . '.');
            }

            $zones[] = [
                'code' => 'US-' . $state,
                'name' => 'United States — ' . $definition['name'],
                'jurisdiction_level' => 'state',
                'country_code' => 'US',
                'state_code' => $state,
                'priority' => 20,
            ];

            $rate = [
                'zone_code' => 'US-' . $state,
                'tax_class' => 'state-baseline',
                'name' => $definition['name'] . ' state-level baseline',
                'rate' => self::STATE_RATES[$state],
                'is_shipping' => false,
            ];

            if ($state === 'DC') {
                $boundary = '2027-10-01T04:00:00Z';
                $rates[] = $rate + ['effective_until' => $boundary];
                $rates[] = array_replace($rate, ['rate' => 700, 'effective_from' => $boundary]);

                continue;
            }

            $rates[] = $rate;
        }

        return new CountryTaxPresetData('US', $classes, [...$preset->zones, ...$zones], $rates);
    }
}
