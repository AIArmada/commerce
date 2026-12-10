<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\AddressLifecycle\Models;

use AIArmada\Addressing\Features\AddressLifecycle\Support\AddressAreaAssignmentOwnerScope;
use AIArmada\Addressing\Features\AddressLifecycle\Support\AddressOwnerGuard;
use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class AddressAreaAssignment extends Model
{
    use HasUuids;

    protected $table = 'address_area_assignments';

    protected $fillable = ['address_id', 'address_area_id', 'role', 'is_primary', 'metadata'];

    protected static function booted(): void
    {
        static::addGlobalScope(new AddressAreaAssignmentOwnerScope);

        static::saving(function (AddressAreaAssignment $assignment): void {
            AddressOwnerGuard::assertAddressIsWritable($assignment->getAttribute('address_id'));

            if ($assignment->exists) {
                $originalAddressId = $assignment->getOriginal('address_id');

                if ($originalAddressId !== null
                    && (string) $originalAddressId !== (string) $assignment->getAttribute('address_id')) {
                    AddressOwnerGuard::assertAddressIsWritable($originalAddressId);
                }
            }
        });

        static::deleting(function (AddressAreaAssignment $assignment): void {
            AddressOwnerGuard::assertAddressIsWritable(
                $assignment->getOriginal('address_id') ?? $assignment->getAttribute('address_id')
            );
        });
    }

    /** @return BelongsTo<Address, $this> */
    public function address(): BelongsTo
    {
        return $this->belongsTo(Address::class);
    }

    /** @return BelongsTo<Model, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(ModelClassGuard::assertModelClass(app(GeographyAdminApi::class)->areaModelClass()), 'address_area_id');
    }

    protected function casts(): array
    {
        return ['is_primary' => 'boolean', 'metadata' => 'array'];
    }
}
