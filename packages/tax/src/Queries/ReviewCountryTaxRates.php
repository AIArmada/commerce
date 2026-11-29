<?php

declare(strict_types=1);

namespace AIArmada\Tax\Queries;

use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Services\TaxCountryRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class ReviewCountryTaxRates
{
    public function __construct(private TaxCountryRegistry $registry) {}

    /**
     * @return list<array{zone: string, tax_class: string, installed: string, baseline: string, status: string, rate_ids: string}>
     */
    public function execute(string $countryCode, ?string $zoneCode = null): array
    {
        $preset = $this->registry->forCountry($countryCode)->preset();

        if ($preset === null) {
            throw new InvalidArgumentException('No country tax preset is available for ' . $countryCode . '.');
        }

        $owner = TaxOwnerScope::resolve([]);
        $definitions = array_values(array_filter($preset->zones, static fn (array $zone): bool => $zoneCode === null || $zone['code'] === $zoneCode));
        $zones = $this->owned(TaxZone::query(), $owner)
            ->whereIn('code', array_column($definitions, 'code'))
            ->get()
            ->keyBy('code');
        $rates = $this->owned(TaxRate::query(), $owner)
            ->whereIn('zone_id', $zones->pluck('id')->all())
            ->get()
            ->groupBy('zone_id');

        $rows = [];

        foreach ($definitions as $definition) {
            $code = $definition['code'];

            $zone = $zones->get($code);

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
            );
            $expectedGeography = $this->geography(
                $definition['type'],
                $definition['countries'],
                $definition['states'] ?? [],
                $definition['postcodes'] ?? [],
                $definition['priority'] ?? 0,
                true,
            );

            if ($installedGeography !== $expectedGeography) {
                $rows[] = $this->row($code, '—', $installedGeography, $expectedGeography, 'zone-different');
            }

            $expected = [];

            foreach ($preset->rates as $rate) {
                if ($rate['zone_code'] !== $code) {
                    continue;
                }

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
                $ids[$rate->tax_class ?? 'standard'][] = $rate->id;
                $actual[$rate->tax_class ?? 'standard'][] = $this->describe(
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
    private function geography(string $type, array $countries, array $states, array $postcodes, int $priority, bool $active): string
    {
        sort($countries);
        sort($states);
        sort($postcodes);

        return sprintf(
            '%s | countries: %s | states: %s | postcodes: %s | priority: %d | %s',
            $type,
            implode(', ', $countries),
            implode(', ', $states),
            implode(', ', $postcodes),
            $priority,
            $active ? 'active' : 'inactive',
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

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function owned(Builder $query, ?Model $owner): Builder
    {
        return OwnerQuery::applyToEloquentBuilder($query->withoutGlobalScope(OwnerScope::class), $owner, includeGlobal: false);
    }
}
