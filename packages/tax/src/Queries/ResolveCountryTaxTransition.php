<?php

declare(strict_types=1);

namespace AIArmada\Tax\Queries;

use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Services\TaxCountryRegistry;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

final readonly class ResolveCountryTaxTransition
{
    public function __construct(private TaxCountryRegistry $registry, private ResolvePresetGeography $geography) {}

    /**
     * @return array{current: TaxRate, zone: TaxZone, next: array{zone_code: string, tax_class: string, name: string, rate: int|float, is_compound?: bool, is_shipping?: bool, priority?: int, description?: string, effective_from?: string, effective_until?: string}}
     */
    public function execute(string $country, string $zoneCode, string $taxClass, string $rateId, int | float $expectedRate, int | float $expectedNewRate, DateTimeInterface $effectiveFrom, bool $lock = false): array
    {
        $boundary = CarbonImmutable::instance($effectiveFrom)->utc();
        $preset = $this->registry->forCountry($country)->preset();

        if ($preset === null) {
            throw new InvalidArgumentException('Country has no tax preset.');
        }

        $definition = null;

        foreach ($preset->zones as $candidate) {
            if ($candidate['code'] === $zoneCode) {
                $definition = $candidate;

                break;
            }
        }

        if ($definition === null) {
            throw new InvalidArgumentException('Zone does not belong to this country preset.');
        }

        $previous = $next = null;

        foreach ($preset->rates as $rate) {
            if ($rate['zone_code'] !== $zoneCode || $rate['tax_class'] !== $taxClass) {
                continue;
            }

            if (isset($rate['effective_until']) && CarbonImmutable::parse($rate['effective_until'], 'UTC')->equalTo($boundary)) {
                if ($previous !== null) {
                    throw new InvalidArgumentException('Multiple predecessor rates require manual review.');
                }

                $previous = $rate;
            }

            if (isset($rate['effective_from']) && CarbonImmutable::parse($rate['effective_from'], 'UTC')->equalTo($boundary)) {
                if ($next !== null) {
                    throw new InvalidArgumentException('Multiple successor rates require manual review.');
                }

                $next = $rate;
            }
        }

        if ($previous === null || $next === null || isset($next['effective_until'])
            || ($previous['is_compound'] ?? false) || ($next['is_compound'] ?? false)
            || (float) $previous['rate'] !== (float) $expectedRate
            || (float) $next['rate'] !== (float) $expectedNewRate) {
            throw new InvalidArgumentException('Only a final, non-compound preset transition with matching reviewed rates can be scheduled.');
        }

        foreach ($preset->rates as $rate) {
            if ($rate['zone_code'] !== $zoneCode || $rate['tax_class'] !== $taxClass || $rate === $next) {
                continue;
            }

            if (! isset($rate['effective_until']) || CarbonImmutable::parse($rate['effective_until'], 'UTC')->greaterThan($boundary)) {
                throw new InvalidArgumentException('The preset contains overlapping or additional future rates.');
            }
        }

        $coverage = $lock ? $this->geography->execute($definition) : null;

        $zone = TaxOwnerScope::applyStrict(TaxZone::query())
            ->where('code', $zoneCode)
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();

        $zone = $zone->count() === 1 ? $zone->first() : null;

        if ($zone === null) {
            throw new InvalidArgumentException('Installed zone differs from the preset or is not accessible.');
        }

        $coverage ??= $this->geography->execute($definition);

        if (! $zone->is_active || $zone->country_id !== $coverage['country_id']
            || $zone->state_id !== $coverage['state_id']
            || ! $this->sameAreas(array_values(array_map(static fn (mixed $id): string => (string) $id, $zone->areas()->pluck('address_area_id')->all())), $coverage['area_ids'])
            || $zone->priority !== ($definition['priority'] ?? 0)
            || $zone->is_additive !== ($definition['is_additive'] ?? false)
            || $zone->jurisdiction_level !== ($definition['jurisdiction_level'] ?? 'national')
            || $zone->requires_jurisdiction_confirmation !== ($definition['requires_jurisdiction_confirmation'] ?? false)) {
            throw new InvalidArgumentException('Installed zone differs from the preset or is not accessible.');
        }

        $class = TaxOwnerScope::applyStrict(TaxClass::query())
            ->where('slug', $taxClass)
            ->where('owner_type', $zone->owner_type)
            ->where('owner_id', $zone->owner_id)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();

        if ($class === null || ! $class->is_active) {
            throw new InvalidArgumentException('An active, owner-specific tax class is required.');
        }

        $records = TaxOwnerScope::applyStrict(TaxRate::query())
            ->where('zone_id', $zone->id)
            ->where('tax_class', $taxClass)
            ->where('owner_type', $zone->owner_type)
            ->where('owner_id', $zone->owner_id)
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();

        $now = CarbonImmutable::now('UTC');

        if ($boundary->lessThanOrEqualTo($now)) {
            throw new InvalidArgumentException('Historical or immediate rate changes require manual review.');
        }

        if (isset($previous['effective_from']) && CarbonImmutable::parse($previous['effective_from'], 'UTC')->greaterThan($now)) {
            throw new InvalidArgumentException('The preset predecessor is not yet effective.');
        }

        $current = $records->firstWhere('id', $rateId);

        if ($current === null || $current->rate === null || ! $current->is_active || $current->effective_until !== null
            || ($current->effective_from !== null && $current->effective_from->greaterThan($now))
            || (float) $current->requiredRate() !== (float) $expectedRate
            || $current->is_compound || $current->is_shipping !== ($previous['is_shipping'] ?? true)
            || $current->priority !== ($previous['priority'] ?? 0)) {
            throw new InvalidArgumentException('Installed rate changed, is already scheduled, or requires manual review.');
        }

        foreach ($records as $record) {
            if ($record->id !== $current->id && $record->is_active
                && ($record->effective_until === null || $record->effective_until->greaterThan($now))) {
                throw new InvalidArgumentException('Another active or future rate exists for this class.');
            }
        }

        return ['current' => $current, 'zone' => $zone, 'next' => $next];
    }

    /**
     * @param  list<string>  $installed
     * @param  list<string>  $preset
     */
    private function sameAreas(array $installed, array $preset): bool
    {
        sort($installed);
        sort($preset);

        return $installed === $preset;
    }
}
