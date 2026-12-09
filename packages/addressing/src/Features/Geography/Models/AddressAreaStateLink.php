<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Models;

use AIArmada\Addressing\Features\Geography\Support\AddressAreaStateBridge;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Explicit host/provider mapping between an AddressArea node and a canonical State row.
 */
class AddressAreaStateLink extends Model
{
    use HasUuids;

    protected static function booted(): void
    {
        static::saved(static fn () => AddressAreaStateBridge::forgetAll());
        static::deleted(static fn () => AddressAreaStateBridge::forgetAll());
        static::saving(static function (AddressAreaStateLink $link): void {
            if ($link->getAttribute('hierarchy_type') === null) {
                $link->setAttribute('hierarchy_type', '');
            }
        });
    }

    protected $table = 'address_area_state_links';

    protected $fillable = [
        'address_area_id',
        'state_id',
        'hierarchy_type',
        'metadata',
    ];

    /**
     * @return BelongsTo<AddressArea, $this>
     */
    public function addressArea(): BelongsTo
    {
        return $this->belongsTo(AddressArea::class, 'address_area_id');
    }

    /**
     * @return BelongsTo<State, $this>
     */
    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class, 'state_id');
    }

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }
}
