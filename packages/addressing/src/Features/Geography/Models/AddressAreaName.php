<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $address_area_id
 * @property string $name
 * @property string $source
 * @property string $name_type
 * @property bool $is_preferred
 * @property-read AddressArea|null $area
 */
final class AddressAreaName extends Model
{
    use HasUuids;

    protected $table = 'address_area_names';

    protected $fillable = [
        'address_area_id',
        'name',
        'source',
        'name_type',
        'is_preferred',
    ];

    /** @return BelongsTo<AddressArea, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(AddressArea::class, 'address_area_id');
    }

    protected function casts(): array
    {
        return ['is_preferred' => 'boolean'];
    }
}
