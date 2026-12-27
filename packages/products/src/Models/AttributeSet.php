<?php

declare(strict_types=1);

namespace AIArmada\Products\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Products\Concerns\EnforcesOwnerUniqueIdentity;
use AIArmada\Products\Concerns\IsCatalogEntity;
use AIArmada\Products\Persistence\CleanupCatalogRelationships;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $name
 * @property string $code
 * @property string|null $description
 * @property bool $is_default
 * @property int $position
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Attribute> $setAttributes
 * @property-read \Illuminate\Database\Eloquent\Collection<int, AttributeGroup> $groups
 */
class AttributeSet extends Model implements Auditable
{
    use EnforcesOwnerUniqueIdentity;
    use HasCommerceAudit;
    use HasFactory;
    use HasOwner {
        scopeForOwner as baseScopeForOwner;
    }
    use HasOwnerScopeConfig;
    use HasUuids;
    use IsCatalogEntity;
    use LogsCommerceActivity;

    protected static string $ownerScopeConfigKey = 'products.owner';

    /**
     * @return list<string>
     */
    protected function uniqueIdentityColumns(): array
    {
        return ['code'];
    }

    protected $fillable = [
        'owner_type',
        'owner_id',
        'name',
        'code',
        'description',
        'is_default',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function getTable(): string
    {
        $tables = config('products.database.tables', []);
        $prefix = config('products.database.table_prefix', 'product_');

        return $tables['attribute_sets'] ?? $prefix . 'attribute_sets';
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForOwner(Builder $query, ?Model $owner = null, bool $includeGlobal = false): Builder
    {
        $ownerToScope = $owner;

        if (func_num_args() < 2) {
            $ownerToScope = OwnerContext::CURRENT;
        }

        $includeGlobalToScope = $includeGlobal;

        if (func_num_args() < 3) {
            $includeGlobalToScope = OwnerScopeConfigFactory::fromConfig('products.owner')->includeGlobal;
        }

        /** @var Builder<static> $scoped */
        $scoped = $this->baseScopeForOwner($query, $ownerToScope, $includeGlobalToScope);

        return $scoped;
    }

    /**
     * Get the attributes in this set.
     *
     * @return BelongsToMany<Attribute, $this, CatalogPivot, 'pivot'>
     */
    public function setAttributes(): BelongsToMany
    {
        return $this->belongsToMany(
            Attribute::class,
            config('products.database.tables.attribute_attribute_set', 'attribute_attribute_set'),
            'attribute_set_id',
            'attribute_id'
        )->using(CatalogPivot::class)->withPivot('position')->orderByPivot('position')->withTimestamps();
    }

    /**
     * Get the attribute groups in this set.
     *
     * @return BelongsToMany<AttributeGroup, $this, CatalogPivot, 'pivot'>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(
            AttributeGroup::class,
            config('products.database.tables.attribute_group_attribute_set', 'attribute_group_attribute_set'),
            'attribute_set_id',
            'attribute_group_id'
        )->using(CatalogPivot::class)->withPivot('position')->orderByPivot('position')->withTimestamps();
    }

    /**
     * Get all attributes organized by group.
     *
     * @return Collection<int, array{group: AttributeGroup, attributes: \Illuminate\Database\Eloquent\Collection<int, Attribute>}>
     */
    public function getGroupedAttributes(): Collection
    {
        $this->loadMissing(['groups.groupAttributes', 'setAttributes']);

        return $this->groups->map(fn (AttributeGroup $group) => [
            'group' => $group,
            'attributes' => $group->groupAttributes->filter(
                fn (Attribute $attr) => $this->setAttributes->contains('id', $attr->id)
            ),
        ]);
    }

    /**
     * Scope to default sets only.
     *
     * @param  Builder<AttributeSet>  $query
     * @return Builder<AttributeSet>
     */
    public function scopeDefault(Builder $query): Builder
    {
        return $query->where('is_default', true);
    }

    protected static function booted(): void
    {
        static::creating(function (AttributeSet $set): void {
            if (! OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                return;
            }

            $hasOwnerType = $set->owner_type !== null;
            $hasOwnerId = $set->owner_id !== null;

            if ($hasOwnerType !== $hasOwnerId) {
                throw new InvalidArgumentException('Invalid owner columns: owner_type and owner_id must be both set or both null.');
            }

            $owner = OwnerContext::resolve();

            if ($owner !== null && $hasOwnerType && ! $set->belongsToOwner($owner)) {
                throw new InvalidArgumentException('Cross-tenant write blocked: attribute set owner does not match the current owner context.');
            }

            if (! OwnerScopeConfigFactory::fromConfig('products.owner')->autoAssignOnCreate) {
                return;
            }

            if ($set->owner_type !== null || $set->owner_id !== null) {
                return;
            }

            if ($owner === null) {
                return;
            }

            $set->assignOwner($owner);
        });

        static::deleting(static function (AttributeSet $set): void {
            app(CleanupCatalogRelationships::class)->beforeAttributeSetDeletion($set);
        });
    }
}
