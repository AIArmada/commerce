<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\ReferenceData\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class Currency extends Model
{
    use HasUuids;

    protected $fillable = [
        'code',
        'name',
        'symbol',
        'symbol_native',
        'precision',
        'symbol_first',
        'decimal_mark',
        'thousands_separator',
    ];

    protected $table = 'currencies';

    protected function casts(): array
    {
        return [
            'precision' => 'integer',
            'symbol_first' => 'boolean',
        ];
    }
}
