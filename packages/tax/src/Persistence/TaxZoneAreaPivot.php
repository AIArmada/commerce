<?php

declare(strict_types=1);

namespace AIArmada\Tax\Persistence;

use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\TaxGeographyReferenceLock;
use AIArmada\Tax\Queries\TaxOwnerScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\Pivot;
use LogicException;

final class TaxZoneAreaPivot extends Pivot
{
    protected $table = 'tax_zone_areas';

    public function getTable(): string
    {
        return match (config('tax.database.tables.tax_zone_areas', 'tax_zone_areas')) {
            'tax_zone_areas' => 'tax_zone_areas',
            default => throw new LogicException('Unknown tax_zone_areas table name.'),
        };
    }

    /** @param array<string, mixed> $options */
    public function save(array $options = []): bool
    {
        $zone = $this->lockZone();
        $areaId = $this->getAttribute('address_area_id');

        if (! is_string($areaId)) {
            throw new AuthorizationException('Invalid tax coverage area identity.');
        }

        TaxGeographyReferenceLock::lockAreas([$areaId], $zone->country_id, $this->getConnectionName());

        return parent::save($options);
    }

    public function delete(): int
    {
        $this->lockZone();

        return parent::delete();
    }

    private function lockZone(): TaxZone
    {
        $zoneId = $this->getAttribute('tax_zone_id');
        $parent = $this->pivotParent;

        $areaClass = ModelClassGuard::assertModelClass(app(GeographyAdminApi::class)->areaModelClass());

        if (! $parent instanceof TaxZone
            || ! $this->pivotRelated instanceof $areaClass
            || ! is_string($zoneId)
            || $zoneId !== $parent->getKey()
            || $parent->getConnection() !== $this->getConnection()
            || ($this->exists && $this->isDirty(['tax_zone_id', 'address_area_id']))) {
            throw new AuthorizationException('Invalid tax coverage association identity.');
        }

        return TaxOwnerScope::lockWritable(TaxZone::on($this->getConnectionName()), [$zoneId])->firstOrFail();
    }
}
