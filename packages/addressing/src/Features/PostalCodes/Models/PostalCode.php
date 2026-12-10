<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\PostalCodes\Models;

use AIArmada\Addressing\Database\Factories\PostalCodeFactory;
use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use AIArmada\Addressing\Features\PostalCodes\Api\AreaCoverageMaintenance;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use RuntimeException;

/**
 * @property string $id
 * @property string $country_code
 * @property string $code
 * @property bool $is_active
 * @property array<string, mixed>|null $metadata
 */
final class PostalCode extends Model
{
    use HasFactory;
    use HasUuids;

    protected static function booted(): void
    {
        static::deleting(static function (PostalCode $postalCode): void {
            app(AreaCoverageMaintenance::class)->clearPostalCode((string) $postalCode->getKey());
        });
    }

    public function delete(): ?bool
    {
        $rejected = new RuntimeException('Model deletion was rejected.');

        try {
            return $this->getConnection()->transaction(function () use ($rejected): ?bool {
                $deleted = parent::delete();

                if ($deleted === false) {
                    throw $rejected;
                }

                return $deleted;
            });
        } catch (RuntimeException $exception) {
            if ($exception === $rejected) {
                return false;
            }

            throw $exception;
        }
    }

    protected $table = 'postal_codes';

    protected $fillable = [
        'country_code',
        'code',
        'is_active',
        'metadata',
    ];

    /** @return BelongsToMany<Model, $this, AddressAreaPostalCode, 'pivot'> */
    public function areas(): BelongsToMany
    {
        return $this->belongsToMany(
            ModelClassGuard::assertModelClass(app(GeographyAdminApi::class)->areaModelClass()),
            'address_area_postal_codes',
            'postal_code_id',
            'address_area_id',
        )
            ->using(AddressAreaPostalCode::class)
            ->withPivot(['source', 'source_id', 'relationship_type', 'is_primary'])
            ->withTimestamps();
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'metadata' => 'array'];
    }

    protected static function newFactory(): PostalCodeFactory
    {
        return PostalCodeFactory::new();
    }
}
