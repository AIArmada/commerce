<?php

declare(strict_types=1);

namespace AIArmada\Tax\Countries\Systems;

use AIArmada\Tax\Countries\DataCountryTaxSystem;
use AIArmada\Tax\Data\CountryTaxPresetData;
use AIArmada\Tax\Data\CountryTaxRateData;
use AIArmada\Tax\Data\CountryTaxZoneData;
use AIArmada\Tax\Queries\ResolveTaxGeography;
use AIArmada\Tax\Services\TaxCalculationMemo;
use InvalidArgumentException;

final class IndiaTaxSystem extends DataCountryTaxSystem
{
    /** Union territories subject to UTGST, expressed in canonical Addressing state codes. */
    private const array UTGST_STATES = ['AN', 'CH', 'DH', 'LA', 'LD'];

    public function __construct()
    {
        parent::__construct('IN', [
            'name' => 'India GST',
            'type' => 'gst',
            'currency' => 'INR',
            'tax_id_label' => 'GSTIN',
            'tax_id_pattern' => '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][0-9A-Z]Z[0-9A-Z]$/D',
            'prices_include_tax' => true,
            'shipping_taxable' => true,
            'rates' => ['zero' => 0, 'exempt' => 0],
        ]);
    }

    protected function buildPreset(): CountryTaxPresetData
    {
        $preset = parent::buildPreset();
        $classes = $preset->classes;
        $rates = $preset->rates;

        foreach (['standard' => 1800, 'reduced' => 500, 'demerit' => 4000] as $band => $rate) {
            foreach (['intra-state' => ['CGST', 'SGST'], 'intra-ut' => ['CGST', 'UTGST'], 'inter-state' => ['IGST']] as $scope => $components) {
                $slug = $scope . '-' . $band;
                $classes[] = ['slug' => $slug, 'name' => $scope . ' ' . $band, 'position' => count($classes), 'is_default' => false];

                foreach ($components as $component) {
                    $rates[] = [
                        'zone_code' => 'IN',
                        'tax_class' => $slug,
                        'name' => $component,
                        'rate' => intdiv($rate, count($components)),
                        'is_shipping' => true,
                    ];
                }
            }
        }

        return new CountryTaxPresetData('IN', $classes, $preset->zones, $rates);
    }

    /**
     * Only ordinary domestic supplies with a trusted, legally determined place
     * of supply may use these component presets. Imports, exports and special
     * interstate treatment (including SEZ supplies) require a separate policy.
     *
     * @param  list<CountryTaxRateData>  $rates
     * @param  array<string, mixed>  $context
     * @return list<CountryTaxRateData>
     */
    public function filterRates(array $rates, CountryTaxZoneData $zone, array $context): array
    {
        $class = $rates[0]->taxClass ?? '';

        if (in_array($class, ['zero', 'exempt'], true)) {
            foreach ($rates as $rate) {
                if ($rate->rate !== 0 && $rate->rate !== 0.0) {
                    throw new InvalidArgumentException('An Indian zero or exempt class must not contain a positive rate.');
                }
            }

            return $rates;
        }

        if (($context['india_domestic_supply_confirmed'] ?? false) !== true || ! isset($context['supplier_tax_address'], $context['tax_address'])) {
            throw new InvalidArgumentException('Indian GST requires a confirmed ordinary domestic supply, supplier tax address and legal place of supply.');
        }

        $resolver = app(ResolveTaxGeography::class);
        $memo = $context['_tax_memo'] ?? null;
        $memo = $memo instanceof TaxCalculationMemo ? $memo : null;
        $supplier = $resolver->execute(['tax_address' => $context['supplier_tax_address']], $memo);
        $destination = $resolver->execute(['tax_address' => $context['tax_address']], $memo);

        if ($supplier === null || $destination === null || $supplier->countryCode !== 'IN' || $destination->countryCode !== 'IN'
            || $supplier->stateId === null || $destination->stateId === null
            || ($zone->stateId !== null && $zone->stateId !== $destination->stateId)) {
            throw new InvalidArgumentException('Indian GST requires canonical Indian supplier and place-of-supply states.');
        }

        if ($supplier->stateId !== $destination->stateId) {
            $scope = 'inter-state';
            $components = ['IGST'];
        } else {
            $stateCode = $destination->stateCode;

            if (! is_string($stateCode) || $stateCode === '') {
                throw new InvalidArgumentException('Indian GST requires an active canonical state code.');
            }

            $unionTerritory = in_array($stateCode, self::UTGST_STATES, true);
            $scope = $unionTerritory ? 'intra-ut' : 'intra-state';
            $components = ['CGST', $unionTerritory ? 'UTGST' : 'SGST'];
        }

        if (! str_starts_with($class, $scope . '-')) {
            throw new InvalidArgumentException('Indian GST supply class does not match the canonical place of supply.');
        }

        $actual = array_map(static fn (CountryTaxRateData $rate): string => $rate->name, $rates);
        sort($actual);
        sort($components);

        if ($actual !== $components) {
            throw new InvalidArgumentException('Indian GST requires exactly the applicable named tax components.');
        }

        foreach ($rates as $rate) {
            if ($rate->isCompound || $rate->rate !== $rates[0]->rate) {
                throw new InvalidArgumentException('Indian GST components must share the same base and equal component rates.');
            }
        }

        return $rates;
    }
}
