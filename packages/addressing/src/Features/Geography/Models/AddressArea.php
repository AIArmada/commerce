<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Models;

use AIArmada\Addressing\Database\Factories\AddressAreaFactory;
use AIArmada\Addressing\Features\Geography\Actions\RemoveGeographyRecordAction;
use AIArmada\Addressing\Features\Geography\Api\GeographyReferenceMaintenance;
use AIArmada\Addressing\Features\Geography\Support\AddressAreaStateBridge;
use AIArmada\Addressing\Features\PostalCodes\Api\PostalCodeAdminApi;
use AIArmada\Addressing\Persistence\GeographyBuilder;
use AIArmada\Addressing\Support\SpatialLocation;
use AIArmada\Addressing\Traits\HasSpatialLocation;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Query\Builder as QueryBuilder;
use LogicException;
use RuntimeException;

/**
 * @property string $id
 * @property string|null $parent_id
 * @property string|null $country_id
 * @property string $country_code
 * @property string $type
 * @property int|null $level
 * @property string $name
 * @property string|null $native_name
 * @property string|null $code
 * @property string $slug
 * @property bool $is_active
 * @property float|null $latitude
 * @property float|null $longitude
 * @property string $source
 * @property string $source_id
 * @property string|null $parent_source_id
 * @property array<string, mixed>|null $source_payload
 * @property CarbonImmutable|null $synced_at
 * @property array<string, mixed>|null $metadata
 * @property-read AddressCountry|null $country
 * @property-read AddressArea|null $parent
 */
final class AddressArea extends Model
{
    use HasFactory;
    use HasSpatialLocation;
    use HasUuids;

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function coveringPoint(Builder $query, float $latitude, float $longitude): void
    {
        SpatialLocation::requireEnabled('postgis');
        SpatialLocation::validateCoordinates($latitude, $longitude);

        $query->whereRaw(
            sprintf('ST_Covers(%s, ST_SetSRID(ST_MakePoint(?, ?), 4326))', SpatialLocation::column($query, 'boundary')),
            [$longitude, $latitude],
        );
    }

    protected static function booted(): void
    {
        static::saved(static function (AddressArea $area): void {
            if ($area->wasRecentlyCreated || $area->wasChanged(['country_id', 'is_active', 'parent_id'])) {
                AddressAreaStateBridge::forgetAll();
            }
        });
    }

    protected function performDeleteOnModel(): void
    {
        $key = $this->referenceDeletionKey();

        app(GeographyReferenceMaintenance::class)->clearArea($key);

        app(RemoveGeographyRecordAction::class)->area($key);

        $this->exists = false;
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

    protected static string $builder = GeographyBuilder::class;

    private function referenceDeletionKey(): string
    {
        $key = $this->getKey();

        if (! is_string($key) || $key !== $this->getRawOriginal($this->getKeyName())) {
            throw new LogicException('Invalid geography deletion identity.');
        }

        $canonical = new self;

        if ($this->getConnection() !== $canonical->getConnection() || $this->getTable() !== $canonical->getTable()) {
            throw new LogicException('Geography deletion requires the canonical connection and table.');
        }

        return $key;
    }

    protected $table = 'address_areas';

    protected $fillable = [
        'country_id',
        'parent_id',
        'country_code',
        'type',
        'level',
        'name',
        'native_name',
        'code',
        'slug',
        'latitude',
        'longitude',
        'source',
        'source_id',
        'parent_source_id',
        'is_active',
        'source_payload',
        'synced_at',
        'metadata',
    ];

    /**
     * @return BelongsTo<AddressCountry, $this>
     */
    public function country(): BelongsTo
    {
        return $this->belongsTo(AddressCountry::class, 'country_id');
    }

    /**
     * @return BelongsTo<AddressArea, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(AddressArea::class, 'parent_id');
    }

    /**
     * @return HasMany<AddressArea, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(AddressArea::class, 'parent_id');
    }

    /**
     * @return HasMany<AddressAreaStateLink, $this>
     */
    public function stateLinks(): HasMany
    {
        return $this->hasMany(AddressAreaStateLink::class, 'address_area_id');
    }

    /** @return HasMany<AddressAreaRelationship, $this> */
    public function incomingAreaRelationships(): HasMany
    {
        return $this->hasMany(AddressAreaRelationship::class, 'child_address_area_id');
    }

    /** @return HasMany<AddressAreaRelationship, $this> */
    public function outgoingAreaRelationships(): HasMany
    {
        return $this->hasMany(AddressAreaRelationship::class, 'parent_address_area_id');
    }

    /** @return HasMany<Model, $this> */
    public function postalCodeCoverage(): HasMany
    {
        return $this->hasMany(ModelClassGuard::assertModelClass(app(PostalCodeAdminApi::class)->areaPostalCodeModelClass()), 'address_area_id');
    }

    /** @return HasMany<AddressAreaName, $this> */
    public function names(): HasMany
    {
        return $this->hasMany(AddressAreaName::class, 'address_area_id');
    }

    /** @return HasMany<AddressAreaRole, $this> */
    public function roles(): HasMany
    {
        return $this->hasMany(AddressAreaRole::class, 'address_area_id');
    }

    /** @return BelongsToMany<AddressArea, $this> */
    public function relatedAreas(): BelongsToMany
    {
        return $this->newSelfAreaLink('parent_address_area_id', 'child_address_area_id', 'relatedAreas');
    }

    /** @return BelongsToMany<AddressArea, $this> */
    public function ancestors(): BelongsToMany
    {
        return $this->newSelfAreaLink('child_address_area_id', 'parent_address_area_id', 'ancestors');
    }

    /** @return BelongsToMany<AddressArea, $this> */
    private function newSelfAreaLink(string $foreignPivotKey, string $relatedPivotKey, string $relation): BelongsToMany
    {
        return $this->belongsToMany(
            AddressArea::class,
            'address_area_relationships',
            $foreignPivotKey,
            $relatedPivotKey,
            relation: $relation,
        )->withPivot(['relationship_type', 'hierarchy_type', 'source', 'valid_from', 'valid_until', 'metadata']);
    }

    /** @return BelongsToMany<Model, $this, Pivot, 'pivot'> */
    public function postalCodes(): BelongsToMany
    {
        $pivotClass = app(PostalCodeAdminApi::class)->areaPostalCodeModelClass();

        if (! is_a($pivotClass, Pivot::class, true)) {
            throw new LogicException(sprintf('Api pivot class [%s] must be an Eloquent pivot class-string.', $pivotClass));
        }

        return $this->belongsToMany(
            ModelClassGuard::assertModelClass(app(PostalCodeAdminApi::class)->postalCodeModelClass()),
            'address_area_postal_codes',
            'address_area_id',
            'postal_code_id',
        )
            ->using($pivotClass)
            ->withPivot(['source', 'source_id', 'relationship_type', 'is_primary'])
            ->withTimestamps();
    }

    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'synced_at' => 'immutable_datetime',
            'source_payload' => 'array',
            'metadata' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function scopeWhereAncestorLink(
        Builder $query,
        ?string $parentId = null,
        ?string $hierarchyType = null,
        string $relationshipType = 'contains',
    ): Builder {
        $pivot = 'address_area_relationships';

        return $query->whereExists(function (QueryBuilder $exists) use ($query, $pivot, $parentId, $hierarchyType, $relationshipType): void {
            $exists->selectRaw('1')
                ->from($pivot)
                ->whereColumn($pivot . '.child_address_area_id', $query->getModel()->getQualifiedKeyName())
                ->where($pivot . '.relationship_type', $relationshipType)
                ->when($parentId !== null, static fn (QueryBuilder $link): QueryBuilder => $link->where($pivot . '.parent_address_area_id', $parentId))
                ->when($hierarchyType !== null, static fn (QueryBuilder $link): QueryBuilder => $link->where($pivot . '.hierarchy_type', $hierarchyType))
                ->where(static function (QueryBuilder $valid) use ($pivot): void {
                    $valid->whereNull($pivot . '.valid_from')->orWhereDate($pivot . '.valid_from', '<=', CarbonImmutable::now());
                })
                ->where(static function (QueryBuilder $valid) use ($pivot): void {
                    $valid->whereNull($pivot . '.valid_until')->orWhereDate($pivot . '.valid_until', '>=', CarbonImmutable::now());
                });
        });
    }

    public function scopeWhereAncestorLinkMissing(Builder $query): Builder
    {
        $pivot = 'address_area_relationships';

        return $query->whereNotExists(function (QueryBuilder $exists) use ($query, $pivot): void {
            $exists->selectRaw('1')
                ->from($pivot)
                ->whereColumn($pivot . '.child_address_area_id', $query->getModel()->getQualifiedKeyName());
        });
    }

    protected static function newFactory(): AddressAreaFactory
    {
        return AddressAreaFactory::new();
    }
}
