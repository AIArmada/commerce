<?php

declare(strict_types=1);

namespace AIArmada\Products\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Products\Actions\CleanupCatalogRelationships;
use AIArmada\Products\Actions\RestoreAttributeGroupFromAudit;
use AIArmada\Products\Concerns\EnforcesOwnerUniqueIdentity;
use AIArmada\Products\Concerns\IsCatalogEntity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use OwenIt\Auditing\Contracts\Auditable;
use OwenIt\Auditing\Models\Audit;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $name
 * @property string $code
 * @property string|null $description
 * @property int $position
 * @property string $visibility
 * @property CarbonImmutable|null $hidden_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Attribute> $groupAttributes
 * @property-read Collection<int, AttributeSet> $attributeSets
 */
final class AttributeGroup extends Model implements Auditable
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
        'position',
        'visibility',
        'hidden_at',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'visibility' => 'string',
            'hidden_at' => 'immutable_datetime',
        ];
    }

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'position' => 0,
        'visibility' => 'visible',
    ];

    protected $table = 'product_attribute_groups';

    /**
     * @param  Builder<static>  $query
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
     * Get the attributes in this group.
     *
     * @return BelongsToMany<Attribute, $this>
     */
    public function groupAttributes(): BelongsToMany
    {
        return $this->belongsToMany(
            Attribute::class,
            'product_attribute_attribute_group',
            'attribute_group_id',
            'attribute_id'
        )->withPivot('position')->orderByPivot('position')->withTimestamps();
    }

    /**
     * Get the attribute sets that include this group.
     *
     * @return BelongsToMany<AttributeSet, $this>
     */
    public function attributeSets(): BelongsToMany
    {
        return $this->belongsToMany(
            AttributeSet::class,
            'product_attribute_group_attribute_set',
            'attribute_group_id',
            'attribute_set_id'
        )->withPivot('position')->orderByPivot('position')->withTimestamps();
    }

    /**
     * Scope to visible groups only.
     *
     * @param  Builder<AttributeGroup>  $query
     * @return Builder<AttributeGroup>
     */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('visibility', 'visible');
    }

    /** @param Audit $audit */
    public function restoreToAuditState($audit, bool $old = true): bool
    {
        return (new RestoreAttributeGroupFromAudit)->handle($this, $audit, $old);
    }

    protected static function booted(): void
    {
        static::creating(function (AttributeGroup $group): void {
            if (! OwnerScopeConfigFactory::fromConfig('products.owner')->enabled) {
                return;
            }

            $hasOwnerType = $group->owner_type !== null;
            $hasOwnerId = $group->owner_id !== null;

            if ($hasOwnerType !== $hasOwnerId) {
                throw new InvalidArgumentException('Invalid owner columns: owner_type and owner_id must be both set or both null.');
            }

            $owner = OwnerContext::resolve();

            if ($owner !== null && $hasOwnerType && ! $group->belongsToOwner($owner)) {
                throw new InvalidArgumentException('Cross-tenant write blocked: attribute group owner does not match the current owner context.');
            }

            if (! OwnerScopeConfigFactory::fromConfig('products.owner')->autoAssignOnCreate) {
                return;
            }

            if ($group->owner_type !== null || $group->owner_id !== null) {
                return;
            }

            if ($owner === null) {
                return;
            }

            $group->assignOwner($owner);
        });

        static::saving(function (AttributeGroup $group): void {
            if ($group->isDirty('visibility')) {
                $group->hidden_at = $group->visibility === 'hidden' ? CarbonImmutable::now() : null;
            }
        });

        static::deleting(static function (AttributeGroup $group): void {
            app(CleanupCatalogRelationships::class)->beforeAttributeGroupDeletion($group);
        });
    }
}
