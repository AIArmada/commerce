<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions;

use AIArmada\Tax\Contracts\TaxZoneResolverCacheInterface;
use AIArmada\Tax\Data\InstallCountryTaxResultData;
use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\ResolvePresetGeography;
use AIArmada\Tax\Queries\TaxOwnerScope;
use AIArmada\Tax\Services\TaxCountryRegistry;
use AIArmada\Tax\Services\ZoneResolver\TaxZoneResolverInterface;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final readonly class InstallCountryTaxAction
{
    public function __construct(
        private TaxCountryRegistry $registry,
        private ResolvePresetGeography $geography,
    ) {}

    public function execute(string $countryCode, bool $setAsDefault = false): InstallCountryTaxResultData
    {
        $preset = $this->registry->forCountry($countryCode)->preset();

        if ($preset === null) {
            throw new InvalidArgumentException('No country tax preset is available for ' . $countryCode . '.');
        }

        $owner = TaxOwnerScope::resolve([]);
        $connection = (new TaxZone)->getConnection();

        return $connection->transaction(function () use ($preset, $owner, $setAsDefault, $connection): InstallCountryTaxResultData {
            $key = $owner === null ? 'global' : $owner->getMorphClass() . ':' . $owner->getKey();
            $connection->select('select pg_advisory_xact_lock(hashtext(?), hashtext(?))', ['tax:install-country', $key]);

            $classesCreated = $classesSkipped = $zonesCreated = $zonesSkipped = $ratesCreated = $ratesSkipped = 0;
            $newZones = [];

            foreach ($preset->classes as $attributes) {
                if (TaxOwnerScope::applyStrict(TaxClass::query())->where('slug', $attributes['slug'])->exists()) {
                    $classesSkipped += 1;

                    continue;
                }

                $this->persist(new TaxClass, $attributes, $owner);
                $classesCreated += 1;
            }

            $installed = TaxOwnerScope::applyStrict(TaxZone::query())->whereIn('code', array_column($preset->zones, 'code'))->pluck('code')->all();
            $missing = array_filter(array_column($preset->zones, null, 'code'), static fn (array $definition): bool => ! in_array($definition['code'], $installed, true));
            $coverages = $this->geography->executeMany($missing);

            foreach ($preset->zones as $attributes) {
                if (! isset($coverages[$attributes['code']])) {
                    $zonesSkipped += 1;

                    continue;
                }

                if ($setAsDefault && $attributes['code'] === $preset->countryCode) {
                    TaxOwnerScope::applyStrict(TaxZone::query())->where('is_default', true)->update(['is_default' => false]);
                    $attributes['is_default'] = true;
                }

                $coverage = $coverages[$attributes['code']];
                unset($attributes['country_code'], $attributes['state_code'], $attributes['area_references']);
                $zone = new TaxZone;
                $this->persist($zone, array_replace($attributes, ['country_id' => $coverage['country_id'], 'state_id' => $coverage['state_id']]), $owner);
                $zone->areas()->sync($coverage['area_ids']);
                $newZones[$attributes['code']] = $zone->id;
                $zonesCreated += 1;
            }

            foreach ($preset->rates as $attributes) {
                $code = $attributes['zone_code'];

                if (isset($newZones[$code]) === false) {
                    $ratesSkipped += 1;

                    continue;
                }

                unset($attributes['zone_code']);
                $attributes['zone_id'] = $newZones[$code];
                $this->persist(new TaxRate, $attributes, $owner);
                $ratesCreated += 1;
            }

            $connection->afterCommit(static function (): void {
                self::clearResolverCache();
            });

            return new InstallCountryTaxResultData(
                $preset->countryCode,
                $classesCreated,
                $classesSkipped,
                $zonesCreated,
                $zonesSkipped,
                $ratesCreated,
                $ratesSkipped,
            );
        });
    }

    private static function clearResolverCache(): void
    {
        if (! app()->bound(TaxZoneResolverInterface::class)) {
            return;
        }

        $resolver = self::resolveZoneResolver();

        if ($resolver instanceof TaxZoneResolverCacheInterface) {
            $resolver->clearCache();
        }
    }

    private static function resolveZoneResolver(): object
    {
        return app(TaxZoneResolverInterface::class);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function persist(TaxClass | TaxZone | TaxRate $record, array $attributes, ?Model $owner): void
    {
        $record->fill($attributes);

        if ($owner !== null) {
            $record->assignOwner($owner);
        }

        if ($record->save() === false) {
            throw new RuntimeException('Country tax preset save was cancelled.');
        }
    }
}
