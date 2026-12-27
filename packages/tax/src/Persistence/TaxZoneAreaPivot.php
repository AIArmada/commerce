<?php

declare(strict_types=1);

namespace AIArmada\Tax\Persistence;

use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\TaxGeographyReferenceLock;
use AIArmada\Tax\Queries\TaxOwnerScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\Pivot;

final class TaxZoneAreaPivot extends Pivot
{
    /** @param array<string, mixed> $options */
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(function () use ($options): bool {
            $zone = $this->lockZone();
            $areaId = $this->getAttribute('address_area_id');

            if (! is_string($areaId)) {
                throw new AuthorizationException('Invalid tax coverage area identity.');
            }

            TaxGeographyReferenceLock::lockAreas([$areaId], $zone->country_id, $this->getConnectionName());

            $saved = parent::save($options);

            if ($saved) {
                TaxZone::clearResolverCache();
            }

            return $saved;
        });
    }

    public function delete(): int
    {
        return $this->getConnection()->transaction(function (): int {
            $this->lockZone();

            $deleted = parent::delete();

            if ($deleted > 0) {
                TaxZone::clearResolverCache();
            }

            return $deleted;
        });
    }

    private function lockZone(): TaxZone
    {
        $zoneId = $this->getAttribute('tax_zone_id');
        $parent = $this->pivotParent;

        if (! $parent instanceof TaxZone
            || ! $this->pivotRelated instanceof AddressArea
            || ! is_string($zoneId)
            || $zoneId !== $parent->getKey()
            || $parent->getConnection() !== $this->getConnection()
            || ($this->exists && $this->isDirty(['tax_zone_id', 'address_area_id']))) {
            throw new AuthorizationException('Invalid tax coverage association identity.');
        }

        return TaxOwnerScope::lockWritable(TaxZone::on($this->getConnectionName()), [$zoneId])->firstOrFail();
    }
}
