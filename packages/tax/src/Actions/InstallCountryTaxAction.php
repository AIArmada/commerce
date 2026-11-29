<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions;

use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\Tax\Contracts\TaxZoneResolverCacheInterface;
use AIArmada\Tax\Data\InstallCountryTaxResultData;
use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\TaxOwnerScope;
use AIArmada\Tax\Services\TaxCountryRegistry;
use AIArmada\Tax\Services\ZoneResolver\TaxZoneResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final readonly class InstallCountryTaxAction
{
    public function __construct(
        private TaxCountryRegistry $registry,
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
            if ($connection->getDriverName() === 'pgsql') {
                $key = $owner === null ? 'global' : $owner->getMorphClass() . ':' . $owner->getKey();
                $connection->select('select pg_advisory_xact_lock(hashtext(?), hashtext(?))', ['tax:install-country', $key]);
            }

            $classesCreated = $classesSkipped = $zonesCreated = $zonesSkipped = $ratesCreated = $ratesSkipped = 0;
            $newZones = [];

            foreach ($preset->classes as $attributes) {
                if ($this->owned(TaxClass::query(), $owner)->where('slug', $attributes['slug'])->exists()) {
                    $classesSkipped += 1;

                    continue;
                }

                $this->persist(new TaxClass, $attributes, $owner);
                $classesCreated += 1;
            }

            foreach ($preset->zones as $attributes) {
                if ($this->owned(TaxZone::query(), $owner)->where('code', $attributes['code'])->exists()) {
                    $zonesSkipped += 1;

                    continue;
                }

                if ($setAsDefault && $attributes['code'] === $preset->countryCode) {
                    $this->owned(TaxZone::query(), $owner)->where('is_default', true)->update(['is_default' => false]);
                    $attributes['is_default'] = true;
                }

                $zone = new TaxZone;
                $this->persist($zone, $attributes, $owner);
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
                if (! app()->bound(TaxZoneResolverInterface::class)) {
                    return;
                }

                $resolver = app(TaxZoneResolverInterface::class);

                if ($resolver instanceof TaxZoneResolverCacheInterface) {
                    $resolver->clearCache();
                }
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
