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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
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
class TaxClass extends Model implements Auditable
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

    protected static function booted(): void
    {
        static::saving(function (self $class): void {
            if (OwnerScopeConfigFactory::fromConfig('tax.owner')->enabled) {
                $owner = OwnerContext::resolve();

                if ($owner === null) {
                    if ($class->owner_type !== null || $class->owner_id !== null) {
                        throw new AuthorizationException('Cannot write owned tax classes without an owner context.');
                    }
                } else {
                    if ($class->owner_type === null && $class->owner_id === null) {
                        if ($class->exists) {
                            throw new AuthorizationException('Cannot mutate global tax classes without explicit global context.');
                        }

                        if (OwnerScopeConfigFactory::fromConfig('tax.owner')->autoAssignOnCreate) {
                            $class->assignOwner($owner);
                        }
                    }

                    if (! $class->belongsToOwner($owner)) {
                        throw new AuthorizationException('Cannot write tax classes outside the current owner scope.');
                    }
                }
            }

            if ($class->exists && $class->isDirty('slug')) {
                throw ValidationException::withMessages([
                    'slug' => 'A tax class slug cannot be changed after creation.',
                ]);
            }

            if (! $class->exists) {
                self::assertSlugIsUnique($class);
            }
        });

        static::deleting(static function (TaxClass $class): void {
            if (TaxClassDeletion::isPrepared($class)) {
                return;
            }

            app(ReassignDeletedTaxClassRatesAction::class)->execute($class);
        });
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

        $query = static::query()
            ->withoutOwnerScope()
            ->where('slug', $slug)
            ->when($class->exists, fn (Builder $builder): Builder => $builder->whereKeyNot($class->getKey()));

        if ($class->owner_type === null && $class->owner_id === null) {
            $query->whereNull('owner_type')->whereNull('owner_id');
        } else {
            $query->where('owner_type', $class->owner_type)->where('owner_id', $class->owner_id);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'slug' => 'The tax class slug has already been taken for this owner.',
            ]);
        }
    }

    // =========================================================================
    // STATIC HELPERS
    // =========================================================================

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

    // =========================================================================
    // SCOPES
    // =========================================================================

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

    // =========================================================================
    // ACTIVITY LOG
    // =========================================================================

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'is_default', 'is_active'])
            ->logOnlyDirty()
            ->useLogName('tax');
    }
}
