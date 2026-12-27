<?php

declare(strict_types=1);

namespace AIArmada\Products\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\Pivot;

class CatalogPivot extends Pivot
{
    use HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';
}
