<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions;

use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\TaxOwnerScope;
use AIArmada\Tax\Services\TaxCountryRegistry;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use RuntimeException;

final readonly class ScheduleCountryTaxRateAction
{
    public function __construct(private TaxCountryRegistry $registry) {}

    public function execute(
        string $country,
        string $zoneCode,
        string $taxClass,
        string $rateId,
        int | float $expectedRate,
        int | float $expectedNewRate,
        DateTimeInterface $effectiveFrom,
    ): string {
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

        $owner = TaxOwnerScope::resolve([]);
        $connection = (new TaxZone)->getConnection();

        return $connection->transaction(function () use ($owner, $definition, $zoneCode, $taxClass, $rateId, $expectedRate, $boundary, $previous, $next): string {
            $zone = TaxOwnerScope::applyStrict(TaxZone::query())
                ->where('code', $zoneCode)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $zone = $zone->count() === 1 ? $zone->first() : null;

            if ($zone === null || ! $zone->is_active || $zone->type->value !== $definition['type']
                || ! $this->sameGeography($zone->countries ?? [], $definition['countries'])
                || ! $this->sameGeography($zone->states ?? [], $definition['states'] ?? [])
                || ! $this->sameGeography($zone->postcodes ?? [], $definition['postcodes'] ?? [])
                || $zone->priority !== ($definition['priority'] ?? 0)) {
                throw new InvalidArgumentException('Installed zone differs from the preset or is not accessible.');
            }

            $class = TaxOwnerScope::applyStrict(TaxClass::query())
                ->where('slug', $taxClass)
                ->lockForUpdate()
                ->first();

            if ($class === null || ! $class->is_active) {
                throw new InvalidArgumentException('An active, owner-specific tax class is required.');
            }

            $records = TaxOwnerScope::applyStrict(TaxRate::query())
                ->where('zone_id', $zone->id)
                ->where('tax_class', $taxClass)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $now = CarbonImmutable::now('UTC');

            if ($boundary->lessThanOrEqualTo($now)) {
                throw new InvalidArgumentException('Historical or immediate rate changes require manual review.');
            }

            if (isset($previous['effective_from']) && CarbonImmutable::parse($previous['effective_from'], 'UTC')->greaterThan($now)) {
                throw new InvalidArgumentException('The preset predecessor is not yet effective.');
            }

            $current = $records->firstWhere('id', $rateId);

            if ($current === null || ! $current->is_active || $current->effective_until !== null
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

            $current->effective_until = $boundary;

            if (! $current->save()) {
                throw new RuntimeException('Closing the current rate was cancelled.');
            }

            unset($next['zone_code']);
            $replacement = new TaxRate;
            $replacement->fill(array_replace($next, ['zone_id' => $zone->id]));

            if ($owner !== null) {
                $replacement->assignOwner($owner);
            }

            if (! $replacement->save()) {
                throw new RuntimeException('Creating the scheduled rate was cancelled.');
            }

            return $replacement->id;
        });
    }

    /**
     * @param  list<string>  $installed
     * @param  list<string>  $preset
     */
    private function sameGeography(array $installed, array $preset): bool
    {
        $installed = TaxZone::normalizeGeography($installed) ?? [];
        $preset = TaxZone::normalizeGeography($preset) ?? [];
        sort($installed);
        sort($preset);

        return $installed === $preset;
    }

}
