<?php

declare(strict_types=1);

namespace AIArmada\Products\Concerns;

use Illuminate\Database\Eloquent\Builder;

trait IsCatalogEntity
{
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position');
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('visibility', 'visible');
    }
}
