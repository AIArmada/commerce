<?php

declare(strict_types=1);

namespace AIArmada\Tax\Persistence;

use AIArmada\Tax\Models\TaxZone;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/** @extends Builder<TaxZone> */
final class TaxZoneBuilder extends Builder
{
    public function delete(): never
    {
        throw new LogicException('Delete tax zones through DeleteTaxZonesAction or model deletion.');
    }

    public function forceDelete(): never
    {
        throw new LogicException('Delete tax zones through DeleteTaxZonesAction or model deletion.');
    }

    public function truncate(): never
    {
        throw new LogicException('Tax zone truncation bypasses dependent record protection.');
    }
}
