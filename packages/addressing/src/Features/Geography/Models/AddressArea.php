<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\Geography\Models;

use AIArmada\Addressing\Database\Factories\AddressAreaFactory;
use AIArmada\Addressing\Features\Geography\Api\GeographyReferenceMaintenance;
use AIArmada\Addressing\Features\Geography\Support\AddressAreaStateBridge;
use AIArmada\Addressing\Features\PostalCodes\Models\AddressAreaPostalCode;
use AIArmada\Addressing\Features\PostalCodes\Models\PostalCode;
use AIArmada\Addressing\Persistence\TransactionalDeletionModel;
use AIArmada\Addressing\Support\AddressingTableResolver;
use AIArmada\Addressing\Support\ModelResolver;
use AIArmada\Addressing\Support\SpatialLocation;
use AIArmada\Addressing\Traits\HasSpatialLocation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;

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
class AddressArea extends TransactionalDeletionModel
{
    /** @use HasFactory<AddressAreaFactory> */
    use HasFactory;

    use HasSpatialLocation;
    use HasUuids;

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function coveringPoint(Builder $query, float $latitude, float $longitude): void
    {
        SpatialLocation::requireEnabled($query->getModel()->getConnection(), 'postgis');
        SpatialLocation::validateCoordinates($latitude, $longitude);

        $boundary = SpatialLocation::column($query, 'boundary');
        $query->whereRaw("ST_Covers({$boundary}, ST_SetSRID(ST_MakePoint(?, ?), 4326))", [$longitude, $latitude]);
    }

    protected static function booted(): void
    {
        static::saved(static function (AddressArea $area): void {
            if ($area->wasRecentlyCreated || $area->wasChanged(['country_id', 'is_active', 'parent_id'])) {
                AddressAreaStateBridge::forgetAll();
            }
        });

        static::deleting(static function (AddressArea $area): void {
            app(GeographyReferenceMaintenance::class)->clearArea((string) $area->getKey());
        });
    }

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
     * Resolve the configured table name, honoring per-instance overrides.
     *
     * The $this->table fallback is load-bearing, not a convenience: Laravel
     * assigns the inner table an alias via setTable() for self-join existence
     * queries, and ignoring it makes the generated SQL join the outer table
     * instead of the alias. Hydrated instances also retain the resolved name
     * here, matching stock Eloquent behavior.
     */
    public function getTable(): string
    {
        return $this->table ?? AddressingTableResolver::resolve('areas');
    }

    /**
     * @return BelongsTo<AddressCountry, $this>
     */
    public function country(): BelongsTo
    {
        return $this->belongsTo(ModelResolver::countryClass(), 'country_id');
    }

    /**
     * @return BelongsTo<AddressArea, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(ModelResolver::areaClass(), 'parent_id');
    }

    /**
     * @return HasMany<AddressArea, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(ModelResolver::areaClass(), 'parent_id');
    }

    /**
     * @return HasMany<AddressAreaStateLink, $this>
     */
    public function stateLinks(): HasMany
    {
        return $this->hasMany(ModelResolver::areaStateLinkClass(), 'address_area_id');
    }

    /** @return HasMany<AddressAreaRelationship, $this> */
    public function incomingAreaRelationships(): HasMany
    {
        return $this->hasMany(ModelResolver::areaRelationshipClass(), 'child_address_area_id');
    }

    /** @return HasMany<AddressAreaRelationship, $this> */
    public function outgoingAreaRelationships(): HasMany
    {
        return $this->hasMany(ModelResolver::areaRelationshipClass(), 'parent_address_area_id');
    }

    /** @return HasMany<AddressAreaPostalCode, $this> */
    public function postalCodeCoverage(): HasMany
    {
        return $this->hasMany(ModelResolver::areaPostalCodeClass(), 'address_area_id');
    }

    /** @return HasMany<AddressAreaName, $this> */
    public function names(): HasMany
    {
        return $this->hasMany(ModelResolver::areaNameClass(), 'address_area_id');
    }

    /** @return HasMany<AddressAreaRole, $this> */
    public function roles(): HasMany
    {
        return $this->hasMany(ModelResolver::areaRoleClass(), 'address_area_id');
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
            ModelResolver::areaClass(),
            AddressingTableResolver::resolve('area_relationships'),
            $foreignPivotKey,
            $relatedPivotKey,
            relation: $relation,
        )->withPivot(['relationship_type', 'hierarchy_type', 'source', 'valid_from', 'valid_until', 'metadata']);
    }

    /** @return BelongsToMany<PostalCode, $this, AddressAreaPostalCode, 'pivot'> */
    public function postalCodes(): BelongsToMany
    {
        return $this->belongsToMany(
            ModelResolver::postalCodeClass(),
            AddressingTableResolver::resolve('area_postal_codes'),
            'address_area_id',
            'postal_code_id',
        )
            ->using(ModelResolver::areaPostalCodeClass())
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

    /**
     * Constrain areas to those under a live ancestor relationship link.
     *
     * Filters the pivot by relationship type (default contains) and validity
     * window without joining the parent area row.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWhereAncestorLink(
        Builder $query,
        ?string $parentId = null,
        ?string $hierarchyType = null,
        string $relationshipType = 'contains',
    ): Builder {
        $pivot = AddressingTableResolver::resolve('area_relationships');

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

    /**
     * Constrain areas to those without any ancestor relationship row.
     *
     * Pairs with scopeWhereAncestorLink for hierarchy filters that must
     * still match root areas.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWhereAncestorLinkMissing(Builder $query): Builder
    {
        $pivot = AddressingTableResolver::resolve('area_relationships');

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
