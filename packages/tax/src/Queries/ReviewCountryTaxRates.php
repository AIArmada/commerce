<?php

declare(strict_types=1);

namespace AIArmada\Tax\Queries;

use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Services\TaxCountryRegistry;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class ReviewCountryTaxRates
{
    public function __construct(private TaxCountryRegistry $registry) {}

    /**
     * @return list<array{zone: string, tax_class: string, installed: string, baseline: string, status: string, rate_ids: string}>
     */
    public function execute(string $countryCode, ?string $zoneCode = null, ?string $zoneId = null): array
    {
        $preset = $this->registry->forCountry($countryCode)->preset();

        if ($preset === null) {
            throw new InvalidArgumentException('No country tax preset is available for ' . $countryCode . '.');
        }

        TaxOwnerScope::resolve([]);
        $definitions = array_values(array_filter($preset->zones, static fn (array $zone): bool => $zoneCode === null || $zone['code'] === $zoneCode));

        if ($definitions === []) {
            return [];
        }

        $zones = TaxOwnerScope::applyStrict(TaxZone::query())
            ->whereIn('code', array_column($definitions, 'code'))
            ->when($zoneId !== null, fn ($query) => $query->whereKey($zoneId))
            ->get(['id', 'code', 'type', 'countries', 'states', 'postcodes', 'priority', 'is_active', 'is_additive', 'jurisdiction_level', 'requires_jurisdiction_confirmation'])
            ->groupBy('code');
        $rates = $zones->isEmpty() ? collect() : TaxOwnerScope::applyStrict(TaxRate::query())
            ->whereIn('zone_id', $zones->flatten(1)->pluck('id')->all())
            ->get(['id', 'zone_id', 'tax_class', 'rate', 'is_shipping', 'is_compound', 'priority', 'is_active', 'effective_from', 'effective_until'])
            ->groupBy('zone_id');
        $presetRates = collect($preset->rates)->groupBy('zone_code');

        $rows = [];

        foreach ($definitions as $definition) {
            $code = $definition['code'];

            $matches = $zones->get($code);

            if ($matches !== null && $matches->count() > 1) {
                $rows[] = $this->row($code, '—', 'Multiple installed zones', 'Unique zone', 'ambiguous-zone');

                continue;
            }

            $zone = $matches?->first();

            if ($zone === null) {
                $rows[] = $this->row($code, '—', 'Not installed', 'Preset zone', 'missing-zone');

                continue;
            }

            $installedGeography = $this->geography(
                $zone->type->value,
                $zone->countries ?? [],
                $zone->states ?? [],
                $zone->postcodes ?? [],
                $zone->priority,
                $zone->is_active,
                $zone->is_additive,
                $zone->jurisdiction_level,
                $zone->requires_jurisdiction_confirmation,
            );
            $expectedGeography = $this->geography(
                $definition['type'],
                $definition['countries'],
                $definition['states'] ?? [],
                $definition['postcodes'] ?? [],
                $definition['priority'] ?? 0,
                true,
                $definition['is_additive'] ?? false,
                $definition['jurisdiction_level'] ?? 'national',
                $definition['requires_jurisdiction_confirmation'] ?? false,
            );

            if ($installedGeography !== $expectedGeography) {
                $rows[] = $this->row($code, '—', $installedGeography, $expectedGeography, 'zone-different');
            }

            $expected = [];

            foreach ($presetRates->get($code, []) as $rate) {
                $expected[$rate['tax_class']][] = $this->describe(
                    $rate['rate'],
                    $rate['is_shipping'] ?? true,
                    $rate['is_compound'] ?? false,
                    $rate['priority'] ?? 0,
                    true,
                    isset($rate['effective_from']) ? CarbonImmutable::parse($rate['effective_from'], 'UTC')->utc()->toIso8601String() : null,
                    isset($rate['effective_until']) ? CarbonImmutable::parse($rate['effective_until'], 'UTC')->utc()->toIso8601String() : null,
                );
            }

            if ($expected === []) {
                $rows[] = $this->row($code, '—', 'Merchant managed', 'No bundled rates', 'no-baseline');

                continue;
            }

            $actual = [];
            $ids = [];

            foreach ($rates->get($zone->id, []) as $rate) {
                $ids[$rate->tax_class ?? ''][] = $rate->id;
                $actual[$rate->tax_class ?? ''][] = $this->describe(
                    $rate->requiredRate(),
                    $rate->is_shipping,
                    $rate->is_compound,
                    $rate->priority,
                    $rate->is_active,
                    $rate->effective_from?->toIso8601String(),
                    $rate->effective_until?->toIso8601String(),
                );
            }

            $classes = array_unique([...array_keys($expected), ...array_keys($actual)]);
            sort($classes);

            foreach ($classes as $class) {
                $baseline = $expected[$class] ?? [];
                $installed = $actual[$class] ?? [];
                sort($baseline);
                sort($installed);
                $rateIds = $ids[$class] ?? [];
                sort($rateIds);

                $status = match (true) {
                    $baseline === $installed => 'matches',
                    $baseline === [] => 'custom-class',
                    $installed === [] => 'missing-class',
                    default => 'different',
                };

                $rows[] = $this->row(
                    $code,
                    $class,
                    implode('; ', $installed),
                    implode('; ', $baseline),
                    $status,
                    implode(', ', $rateIds),
                );
            }
        }

        return $rows;
    }

    /**
     * @param  list<string>  $countries
     * @param  list<string>  $states
     * @param  list<string>  $postcodes
     */
    private function geography(string $type, array $countries, array $states, array $postcodes, int $priority, bool $active, bool $additive, string $level, bool $confirmation): string
    {
        $countries = TaxZone::normalizeGeography($countries) ?? [];
        $states = TaxZone::normalizeGeography($states) ?? [];
        $postcodes = TaxZone::normalizeGeography($postcodes) ?? [];
        sort($countries);
        sort($states);
        sort($postcodes);

        return sprintf(
            '%s | countries: %s | states: %s | postcodes: %s | priority: %d | %s | %s | %s | confirmation: %s',
            $type,
            implode(', ', $countries),
            implode(', ', $states),
            implode(', ', $postcodes),
            $priority,
            $active ? 'active' : 'inactive',
            $additive ? 'additive' : 'exclusive',
            $level,
            $confirmation ? 'required' : 'not required',
        );
    }

    private function describe(int | float $rate, bool $shipping, bool $compound, int $priority, bool $active, ?string $from, ?string $until): string
    {
        return sprintf(
            '%s%% | shipping: %s | compound: %s | priority: %d | %s | [%s, %s)',
            mb_rtrim(mb_rtrim(number_format($rate / 100, 3, '.', ''), '0'), '.'),
            $shipping ? 'yes' : 'no',
            $compound ? 'yes' : 'no',
            $priority,
            $active ? 'active' : 'inactive',
            $from ?? 'open',
            $until ?? 'open',
        );
    }

    /** @return array{zone: string, tax_class: string, installed: string, baseline: string, status: string, rate_ids: string} */
    private function row(string $zone, string $class, string $installed, string $baseline, string $status, string $rateIds = ''): array
    {
        return ['zone' => $zone, 'tax_class' => $class, 'installed' => $installed, 'baseline' => $baseline, 'status' => $status, 'rate_ids' => $rateIds];
    }
}
