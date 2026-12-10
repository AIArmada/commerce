<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\PostalCodes\Models;

use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use LogicException;

/**
 * @property string $address_area_id
 * @property string $postal_code_id
 * @property string $source
 * @property string|null $source_id
 * @property string $relationship_type
 * @property bool $is_primary
 */
final class AddressAreaPostalCode extends Pivot
{
    use HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'address_area_postal_codes';

    public function getTable(): string
    {
        return match (config('addressing.database.tables.address_area_postal_codes', 'address_area_postal_codes')) {
            'address_area_postal_codes' => 'address_area_postal_codes',
            default => throw new LogicException('Unknown addressing address_area_postal_codes table name.'),
        };
    }

    protected $fillable = [
        'address_area_id',
        'postal_code_id',
        'source',
        'source_id',
        'relationship_type',
        'is_primary',
    ];

    /** @return BelongsTo<Model, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(ModelClassGuard::assertModelClass(app(GeographyAdminApi::class)->areaModelClass()), 'address_area_id');
    }

    /** @return BelongsTo<PostalCode, $this> */
    public function postalCode(): BelongsTo
    {
        return $this->belongsTo(PostalCode::class, 'postal_code_id');
    }

    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }
}
