<?php

declare(strict_types=1);

namespace AIArmada\Tax\Countries;

use AIArmada\Tax\Data\CountryTaxPresetData;
use AIArmada\Tax\Data\TaxSystemType;

class DataCountryTaxSystem extends BaseCountryTaxSystem
{
    private ?CountryTaxPresetData $cachedPreset = null;

    /**
     * @param  array{name: string, type: string, currency: string, tax_id_label: string, prices_include_tax: bool, shipping_taxable: bool, tax_id_pattern?: string, rates: array<string, int>, regions?: array<string, array{name: string, state_code: string, rates: array<string, int>}>, rate_windows?: array<string, list<array{rate: int, effective_from?: string, effective_until?: string}>>, rate_changes?: array<string, array{previous_rate: int, effective_from: string}>, temporary_rates?: array<string, array{rate: int, effective_from: ?string, effective_until: string}>, eu?: bool}  $definition
     */
    public function __construct(
        private readonly string $code,
        private readonly array $definition,
    ) {}

    public function countryCode(): string
    {
        return $this->code;
    }

    public function name(): string
    {
        return $this->definition['name'];
    }

    public function type(): TaxSystemType
    {
        return TaxSystemType::from($this->definition['type']);
    }

    public function currency(): string
    {
        return $this->definition['currency'];
    }

    public function taxIdLabel(): string
    {
        return $this->definition['tax_id_label'];
    }

    public function pricesIncludeTax(): bool
    {
        return $this->definition['prices_include_tax'];
    }

    public function shippingTaxable(): bool
    {
        return $this->definition['shipping_taxable'];
    }

    public function validateTaxId(string $taxId): bool
    {
        if (in_array($this->type(), [TaxSystemType::None, TaxSystemType::Unspecified], true)) {
            return false;
        }

        $pattern = $this->definition['tax_id_pattern'] ?? null;
        $normalized = preg_replace('/\s+/', '', mb_strtoupper(mb_trim($taxId)));

        return $normalized !== null && $normalized !== '' && ($pattern === null || preg_match($pattern, $normalized) === 1);
    }

    public function hasPreset(): bool
    {
        return true;
    }

    public function preset(): CountryTaxPresetData
    {
        return $this->cachedPreset ??= $this->buildPreset();
    }

    protected function buildPreset(): CountryTaxPresetData
    {
        $classes = [];
        $rates = [];

        foreach ($this->definition['rates'] as $slug => $rate) {
            $classes[] = ['slug' => $slug, 'name' => ucfirst($slug), 'position' => count($classes), 'is_default' => $slug === 'standard'];
            $attributes = [
                'zone_code' => $this->code,
                'tax_class' => $slug,
                'name' => $this->name() . ' ' . ucfirst($slug),
                'rate' => $rate,
                'is_shipping' => $this->shippingTaxable() && $slug === 'standard',
            ];

            $windows = $this->definition['rate_windows'][$slug] ?? null;

            if ($windows !== null) {
                foreach ($windows as $window) {
                    $rates[] = array_replace($attributes, $window);
                }

                continue;
            }

            $change = $this->definition['rate_changes'][$slug] ?? null;
            if ($change !== null) {
                $rates[] = array_replace($attributes, [
                    'name' => $attributes['name'] . ' (previous)',
                    'rate' => $change['previous_rate'],
                    'effective_until' => $change['effective_from'],
                ]);
                $rates[] = $attributes + ['effective_from' => $change['effective_from']];

                continue;
            }

            $temporary = $this->definition['temporary_rates'][$slug] ?? null;

            if ($temporary === null) {
                $rates[] = $attributes;

                continue;
            }

            if ($temporary['effective_from'] !== null) {
                $rates[] = $attributes + ['effective_until' => $temporary['effective_from']];
            }
            $rates[] = array_replace($attributes, [
                'name' => $attributes['name'] . ' (temporary)',
                'rate' => $temporary['rate'],
                ...($temporary['effective_from'] === null ? [] : ['effective_from' => $temporary['effective_from']]),
                'effective_until' => $temporary['effective_until'],
            ]);
            $rates[] = $attributes + ['effective_from' => $temporary['effective_until']];
        }

        $zones = [[
            'code' => $this->code,
            'name' => $this->name(),
            'country_code' => $this->code,
            'priority' => 10,
        ]];

        foreach ($this->definition['regions'] ?? [] as $code => $region) {
            $zones[] = [
                'code' => $code,
                'name' => $region['name'],
                'jurisdiction_level' => 'state',
                'country_code' => $this->code,
                'state_code' => $region['state_code'],
                'priority' => 20,
            ];

            foreach ($region['rates'] as $slug => $rate) {
                if (! in_array($slug, array_column($classes, 'slug'), true)) {
                    $classes[] = ['slug' => $slug, 'name' => ucfirst($slug), 'position' => count($classes), 'is_default' => false];
                }

                $rates[] = [
                    'zone_code' => $code,
                    'tax_class' => $slug,
                    'name' => $region['name'] . ' ' . ucfirst($slug),
                    'rate' => $rate,
                    'is_shipping' => $this->shippingTaxable() && $slug === 'standard',
                ];
            }
        }

        return new CountryTaxPresetData($this->code, $classes, $zones, $rates);
    }
}
