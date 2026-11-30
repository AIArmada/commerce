<?php

declare(strict_types=1);

namespace AIArmada\Tax\Data;

final readonly class CountryTaxPresetData
{
    /**
     * @param  list<array{slug: string, name: string, description?: string, is_default?: bool, position?: int}>  $classes
     * @param  list<array{code: string, name: string, type: 'country'|'state'|'postcode', countries: list<string>, states?: list<string>, postcodes?: list<string>, priority?: int, is_default?: bool, description?: string, is_additive?: bool, jurisdiction_level?: string, requires_jurisdiction_confirmation?: bool}>  $zones
     * @param  list<array{zone_code: string, tax_class: string, name: string, rate: int|float, is_compound?: bool, is_shipping?: bool, priority?: int, description?: string, effective_from?: string, effective_until?: string}>  $rates
     */
    public function __construct(
        public string $countryCode,
        public array $classes,
        public array $zones,
        public array $rates,
    ) {}
}
