<?php

declare(strict_types=1);

namespace AIArmada\Tax\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Persistence\DeletesAtomically;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Tax\Actions\ReassignDeletedTaxClassRatesAction;
use AIArmada\Tax\Database\Factories\TaxClassFactory;
use AIArmada\Tax\Persistence\TaxClassDeletion;
use AIArmada\Tax\Persistence\TaxModel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Validation\ValidationException;
use OwenIt\Auditing\Contracts\Auditable;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Represents a tax class for categorizing products.
 *
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property bool $is_default
 * @property bool $is_active
 * @property int $position
 */
class TaxClass extends TaxModel implements Auditable
{
    use DeletesAtomically;
    use HasCommerceAudit;

    /** @use HasFactory<TaxClassFactory> */
    use HasFactory;

    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    public const string DEFAULT_SLUG = 'standard';

    public const array RESERVED_SLUGS = [self::DEFAULT_SLUG, 'reduced', 'zero', 'exempt'];

    protected static string $ownerScopeConfigKey = 'tax.owner';

    use LogsCommerceActivity;

    protected $fillable = [
        'name',
        'slug',
        'description',
        'is_default',
        'is_active',
        'position',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_default' => false,
        'is_active' => true,
        'position' => 0,
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    protected function lockTaxReferences(): void
    {
        $this->guardSave();
    }

    protected function guardSave(): void
    {
        $config = OwnerScopeConfigFactory::forModelClass($this::class);

        if ($config->enabled) {
            $owner = OwnerContext::resolveConfigured($config);
            $ownerType = $this->getAttribute($config->ownerTypeColumn);
            $ownerId = $this->getAttribute($config->ownerIdColumn);

            if ($owner === null) {
                if ($ownerType !== null || $ownerId !== null) {
                    throw new AuthorizationException('Cannot write owned tax classes without an owner context.');
                }

                OwnerContext::assertResolvedOrExplicitGlobal($owner);
            } else {
                if ($ownerType === null && $ownerId === null) {
                    if ($this->exists) {
                        throw new AuthorizationException('Cannot mutate global tax classes without explicit global context.');
                    }

                    if ($config->autoAssignOnCreate) {
                        $this->assignOwner($owner);
                    }
                }

                if (! $this->belongsToOwner($owner)) {
                    throw new AuthorizationException('Cannot write tax classes outside the current owner scope.');
                }
            }
        }

        if ($this->exists && $this->isDirty('slug')) {
            throw ValidationException::withMessages([
                'slug' => 'A tax class slug cannot be changed after creation.',
            ]);
        }

        if (! $this->exists) {
            self::assertSlugIsUnique($this);
        }
    }

    protected function performDeleteOnModel(): void
    {
        if (! TaxClassDeletion::isPrepared($this)) {
            app(ReassignDeletedTaxClassRatesAction::class)->execute($this);
        }

        parent::performDeleteOnModel();
    }

    public static function isReservedSlug(string $slug): bool
    {
        return in_array(mb_strtolower(mb_trim($slug)), self::RESERVED_SLUGS, true);
    }

    public static function canonicalSlug(string $slug): string
    {
        $slug = mb_trim($slug);

        return self::isReservedSlug($slug) ? mb_strtolower($slug) : $slug;
    }

    private static function assertSlugIsUnique(self $class): void
    {
        $slug = (string) $class->getAttribute('slug');

        if ($slug === '') {
            return;
        }

        $config = OwnerScopeConfigFactory::forModelClass($class::class);
        $query = $class->newQuery()
            ->withoutOwnerScope()
            ->where('slug', $slug)
            ->when($class->exists, fn (Builder $builder): Builder => $builder->whereKeyNot($class->getKey()));

        if ($class->getAttribute($config->ownerTypeColumn) === null && $class->getAttribute($config->ownerIdColumn) === null) {
            $query->whereNull($config->ownerTypeColumn)->whereNull($config->ownerIdColumn);
        } else {
            $query->where($config->ownerTypeColumn, $class->getAttribute($config->ownerTypeColumn))->where($config->ownerIdColumn, $class->getAttribute($config->ownerIdColumn));
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'slug' => 'The tax class slug has already been taken for this owner.',
            ]);
        }
    }

    /**
     * Create a new factory instance for the model.
     */
    protected static function newFactory(): TaxClassFactory
    {
        return TaxClassFactory::new();
    }

    /**
     * Get the default tax class.
     */
    public static function getDefault(): ?self
    {
        /** @var self|null $class */
        $class = static::query()
            ->default()
            ->first();

        return $class;
    }

    /**
     * Get a tax class by slug.
     */
    public static function findBySlug(string $slug): ?self
    {
        /** @var self|null $class */
        $class = static::query()
            ->where('slug', $slug)
            ->first();

        return $class;
    }

    public function getTable(): string
    {
        return (string) config('tax.database.tables.tax_classes', 'tax_classes');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeDefault(Builder $query): Builder
    {
        return $query->where('is_default', true);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position', 'asc');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'is_default', 'is_active'])
            ->logOnlyDirty()
            ->useLogName('tax');
    }
}
