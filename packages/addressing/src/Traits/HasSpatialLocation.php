<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Traits;

use AIArmada\Addressing\Support\SpatialLocation;
use AIArmada\CommerceSupport\Support\IdentifierExpression;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

trait HasSpatialLocation
{
    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function withinRadius(Builder $query, float $latitude, float $longitude, float $meters): void
    {
        SpatialLocation::requireEnabled($query->getModel()->getConnection(), 'postgis');
        SpatialLocation::validateCoordinates($latitude, $longitude);

        if (! is_finite($meters) || $meters < 0) {
            throw new InvalidArgumentException('Radius must be a finite, non-negative number of meters.');
        }

        $query->whereRaw(new IdentifierExpression('ST_DWithin(%s, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, ?)', [$query->qualifyColumn('location')]), [
            $longitude,
            $latitude,
            $meters,
        ]);
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function inGeohash(Builder $query, string $prefix): void
    {
        SpatialLocation::requireEnabled($query->getModel()->getConnection(), 'geohash');

        if (preg_match('/\\A[0123456789bcdefghjkmnpqrstuvwxyz]{1,12}\\z/', $prefix) !== 1) {
            throw new InvalidArgumentException('Expected a lowercase geohash prefix of 1 to 12 characters.');
        }

        $column = $query->qualifyColumn('geohash');
        $query->where($column, '>=', $prefix)->where($column, '<', $prefix . '{');
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function inH3Cell(Builder $query, float $latitude, float $longitude): void
    {
        SpatialLocation::requireEnabled($query->getModel()->getConnection(), 'h3');
        SpatialLocation::validateCoordinates($latitude, $longitude);

        $query->whereRaw(new IdentifierExpression('%s = h3_latlng_to_cell(point(?, ?), 9)', [$query->qualifyColumn('h3_cell')]), [$longitude, $latitude]);
    }
}
