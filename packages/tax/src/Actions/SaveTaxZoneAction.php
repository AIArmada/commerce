<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions;

use AIArmada\Tax\Contracts\TaxZoneResolverCacheInterface;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Persistence\TaxZoneAreaWriter;
use AIArmada\Tax\Queries\TaxGeographyReferenceLock;
use AIArmada\Tax\Queries\TaxOwnerScope;
use AIArmada\Tax\Services\ZoneResolver\TaxZoneResolverInterface;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class SaveTaxZoneAction
{
    public function __construct(private TaxZoneAreaWriter $areas) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function execute(array $attributes, int | string | null $id = null): TaxZone
    {
        $connection = (new TaxZone)->getConnection();

        return $connection->transaction(function () use ($attributes, $id, $connection): TaxZone {
            TaxOwnerScope::resolve([]);

            $record = $id === null
                ? new TaxZone
                : TaxOwnerScope::lockWritable(TaxZone::query(), [$id])->firstOrFail();

            $record->fill(Arr::only($attributes, [
                'name',
                'code',
                'description',
                'country_id',
                'state_id',
                'is_additive',
                'jurisdiction_level',
                'requires_jurisdiction_confirmation',
                'priority',
                'is_default',
                'is_active',
                'prices_include_tax',
                'shipping_taxable',
            ]));

            $ids = null;

            if (array_key_exists('area_ids', $attributes)) {
                $ids = $attributes['area_ids'];

                if (! is_array($ids) || ! array_is_list($ids)) {
                    throw ValidationException::withMessages(['area_ids' => 'Select valid addressing areas.']);
                }

                foreach ($ids as $areaId) {
                    if (! is_string($areaId) || $areaId === '') {
                        throw ValidationException::withMessages(['area_ids' => 'Select valid addressing areas.']);
                    }
                }

                $ids = array_values(array_unique($ids));

                TaxGeographyReferenceLock::lockCountryAndState($record->country_id, $record->state_id, $record->getConnectionName());
                TaxGeographyReferenceLock::lockAreas($ids, $record->country_id, $record->getConnectionName());

                if ($record->exists && $record->isDirty('country_id')) {
                    $this->areas->detachAll($record);
                }
            }

            if (! $record->save()) {
                throw new RuntimeException('Tax zone save was cancelled.');
            }

            if ($ids !== null) {
                $this->areas->sync($record, $ids);
                $record->unsetRelation('areas');
            }

            self::clearResolverCache();
            $connection->afterCommit(self::clearResolverCache(...));

            return $record;
        });
    }

    private static function clearResolverCache(): void
    {
        if (! app()->bound(TaxZoneResolverInterface::class)) {
            return;
        }

        $resolver = app(TaxZoneResolverInterface::class);

        if ($resolver instanceof TaxZoneResolverCacheInterface) {
            $resolver->clearCache();
        }
    }
}
