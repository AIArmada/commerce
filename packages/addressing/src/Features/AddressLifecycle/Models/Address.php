<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\AddressLifecycle\Models;

use AIArmada\Addressing\Contracts\AddressAssignmentWriter;
use AIArmada\Addressing\Contracts\AddressFormatter;
use AIArmada\Addressing\Contracts\AddressNormalizer;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Database\Factories\AddressFactory;
use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressDeletionCleanup;
use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use AIArmada\Addressing\Traits\HasSpatialLocation;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * @property string $id
 * @property string|null $country_id
 * @property string|null $label
 * @property string|null $line1
 * @property string|null $line2
 * @property string|null $line3
 * @property string|null $city
 * @property string|null $state_id
 * @property string|null $city_id
 * @property string|null $state
 * @property string|null $postcode
 * @property string|null $country
 * @property string|null $country_code
 * @property string|null $formatted_address
 * @property list<string>|null $formatted_lines
 * @property array<array-key, mixed>|null $components
 * @property float|null $latitude
 * @property float|null $longitude
 * @property string|null $google_place_id
 * @property string|null $google_feature_id
 * @property string|null $google_cid
 * @property string|null $google_entity_id
 * @property array<array-key, mixed>|null $metadata
 * @property string|null $google_maps_url
 * @property string|null $waze_url
 * @property array<array-key, mixed>|null $navigation_links
 * @property-read Addressable|null $pivot
 */
final class Address extends Model
{
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasSpatialLocation;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'addressing.owner';

    /**
     * Attributes consumed by the address normalizer. Saves that touch none of
     * these skip normalization (and its reference-table lookups) entirely.
     *
     * @var list<string>
     */
    public const array NORMALIZED_ATTRIBUTES = [
        'country_id',
        'state_id',
        'city_id',
        'label',
        'line1',
        'line2',
        'line3',
        'city',
        'state',
        'postcode',
        'country',
        'country_code',
        'components',
        'latitude',
        'longitude',
        'google_place_id',
        'google_feature_id',
        'google_cid',
        'google_entity_id',
        'google_maps_url',
        'waze_url',
        'navigation_links',
    ];

    protected static function booted(): void
    {
        static::saving(function (Address $address): void {
            if ($address->exists && ! $address->isDirty(self::NORMALIZED_ATTRIBUTES)) {
                return;
            }

            $preserveFormatted = $address->isDirty(['formatted_address', 'formatted_lines']);
            $normalized = app(AddressNormalizer::class)->normalize($address->attributesToArray());
            $address->forceFill($normalized->toModelAttributes());

            if (! $preserveFormatted) {
                $address->forceFill($address->regeneratedFormattedAttributes($normalized));
            }
        });

        static::updated(function (Address $address): void {
            if (! $address->wasChanged(['country_code', 'country_id', 'state_id'])) {
                return;
            }

            app(AddressAssignmentWriter::class)->pruneIncompatibleAssignments((string) $address->getKey());
        });

        static::deleting(static function (Address $address): void {
            app(AddressDeletionCleanup::class)->execute((string) $address->getKey());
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

    /**
     * @return array{formatted_address: string|null, formatted_lines: list<string>|null}
     */
    private function regeneratedFormattedAttributes(AddressData $normalized): array
    {
        $formatted = app(AddressFormatter::class)->format($normalized);

        if (mb_trim($formatted) === '') {
            return ['formatted_address' => null, 'formatted_lines' => null];
        }

        return ['formatted_address' => $formatted, 'formatted_lines' => explode("\n", $formatted)];
    }

    protected $table = 'addresses';

    protected $fillable = [
        'country_id',
        'state_id',
        'city_id',
        'label',
        'line1',
        'line2',
        'line3',
        'city',
        'state',
        'postcode',
        'country',
        'country_code',
        'formatted_address',
        'formatted_lines',
        'components',
        'latitude',
        'longitude',
        'metadata',
        'google_maps_url',
        'google_place_id',
        'google_feature_id',
        'google_cid',
        'google_entity_id',
        'waze_url',
        'navigation_links',
    ];

    public function setAttribute($key, $value): mixed
    {
        return match ($key) {
            'label',
            'line1',
            'line2',
            'line3',
            'city',
            'state',
            'postcode',
            'country',
            'country_code',
            'formatted_address',
            'google_place_id',
            'google_feature_id',
            'google_cid',
            'google_entity_id',
            'google_maps_url',
            'waze_url' => parent::setAttribute(
                $key,
                is_string($value) ? mb_trim($value) : $value,
            ),
            default => parent::setAttribute($key, $value),
        };
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function country(): BelongsTo
    {
        return $this->belongsTo(ModelClassGuard::assertModelClass(app(GeographyAdminApi::class)->countryModelClass()), 'country_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function state(): BelongsTo
    {
        return $this->belongsTo(ModelClassGuard::assertModelClass(app(GeographyAdminApi::class)->stateModelClass()), 'state_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(ModelClassGuard::assertModelClass(app(GeographyAdminApi::class)->cityModelClass()), 'city_id');
    }

    /** @return HasMany<AddressAreaAssignment, $this> */
    public function areaAssignments(): HasMany
    {
        return $this->hasMany(AddressAreaAssignment::class, 'address_id');
    }

    public function toAddressData(): AddressData
    {
        return AddressData::from([...$this->attributesToArray(), 'area_assignments' => $this->areaAssignments()->where('is_primary', true)->pluck('address_area_id', 'role')->all()]);
    }

    /**
     * @return HasMany<Addressable, $this>
     */
    public function addressableLinks(): HasMany
    {
        return $this->hasMany(Addressable::class, 'address_id');
    }

    protected function casts(): array
    {
        return [
            'formatted_lines' => 'array',
            'components' => 'array',
            'latitude' => 'float',
            'longitude' => 'float',
            'metadata' => 'array',
            'navigation_links' => 'array',
        ];
    }

    protected static function newFactory(): AddressFactory
    {
        return AddressFactory::new();
    }
}
