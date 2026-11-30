<?php

declare(strict_types=1);

namespace AIArmada\Tax\Models;

use AIArmada\Addressing\Data\ResolvedAddressGeographyData;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\Addressing\Support\ModelResolver;
use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Persistence\DeletesAtomically;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Tax\Actions\CascadeTaxZoneDeletionAction;
use AIArmada\Tax\Contracts\TaxZoneResolverCacheInterface;
use AIArmada\Tax\Database\Factories\TaxZoneFactory;
use AIArmada\Tax\Services\ZoneResolver\TaxZoneResolverInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;
use OwenIt\Auditing\Contracts\Auditable;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Represents a legal tax jurisdiction linked to canonical addressing geography.
 *
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $name
 * @property string $code
 * @property string|null $description
 * @property string|null $country_id
 * @property string|null $state_id
 * @property-read AddressCountry|null $country
 * @property-read State|null $state
 * @property int $priority
 * @property bool $is_additive
 * @property string $jurisdiction_level
 * @property bool $requires_jurisdiction_confirmation
 * @property bool $is_default
 * @property bool $is_active
 * @property bool|null $prices_include_tax
 * @property bool|null $shipping_taxable
 */
class TaxZone extends Model implements Auditable
{
    use DeletesAtomically;
    use HasCommerceAudit;

    /** @use HasFactory<TaxZoneFactory> */
    use HasFactory;

    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'tax.owner';

    use LogsCommerceActivity;

    protected $fillable = [
        'name',
        'code',
        'description',
        'country_id',
        'state_id',
        'is_additive',
        'jurisdiction_level',
        'requires_jurisdiction_confirmation',
        'priority',
        'is_default',
        'is_active',
        'prices_include_tax',
        'shipping_taxable',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_additive' => false,
        'jurisdiction_level' => 'national',
        'requires_jurisdiction_confirmation' => false,
        'priority' => 0,
        'is_default' => false,
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'is_additive' => 'boolean',
            'requires_jurisdiction_confirmation' => 'boolean',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'prices_include_tax' => 'boolean',
            'shipping_taxable' => 'boolean',
        ];
    }

    // =========================================================================
    // STATIC HELPERS
    // =========================================================================

    /**
     * Create a new factory instance for the model.
     */
    protected static function newFactory(): TaxZoneFactory
    {
        return TaxZoneFactory::new();
    }

    public function getTable(): string
    {
        return (string) config('tax.database.tables.tax_zones', 'tax_zones');
    }

    // =========================================================================
    // RELATIONSHIPS
    // =========================================================================

    /**
     * @return HasMany<TaxRate, $this>
     */
    public function rates(): HasMany
    {
        return $this->hasMany(TaxRate::class, 'zone_id');
    }

    /** @return BelongsTo<AddressCountry, $this> */
    public function country(): BelongsTo
    {
        return $this->belongsTo(ModelResolver::countryClass(), 'country_id');
    }

    /** @return BelongsTo<State, $this> */
    public function state(): BelongsTo
    {
        return $this->belongsTo(ModelResolver::stateClass(), 'state_id');
    }

    /** @return BelongsToMany<AddressArea, $this> */
    public function areas(): BelongsToMany
    {
        return $this->belongsToMany(ModelResolver::areaClass(), (string) config('tax.database.tables.tax_zone_areas', 'tax_zone_areas'), 'tax_zone_id', 'address_area_id');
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
    public function scopeForGeography(Builder $query, ResolvedAddressGeographyData $geography): Builder
    {
        return $query->active()
            ->where(function (Builder $builder) use ($geography): void {
                $builder->whereNull('country_id')->orWhere('country_id', $geography->countryId);
            })
            ->where(function (Builder $builder) use ($geography): void {
                $builder->whereNull('state_id');

                if ($geography->stateId !== null) {
                    $builder->orWhere('state_id', $geography->stateId);
                }
            })
            ->where(function (Builder $builder) use ($geography): void {
                $builder->whereDoesntHave('areas');

                if ($geography->areaIds !== []) {
                    $builder->orWhereHas('areas', static fn (Builder $areas): Builder => $areas
                        ->whereKey($geography->areaIds)
                        ->where('is_active', true)
                        ->where('country_id', $geography->countryId));
                }
            })
            ->orderByDesc('priority');
    }

    // =========================================================================
    // ACTIVITY LOG
    // =========================================================================

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'country_id', 'state_id', 'is_active'])
            ->logOnlyDirty()
            ->useLogName('tax');
    }

    // =========================================================================
    // BOOT
    // =========================================================================

    protected static function booted(): void
    {
        static::saving(function (self $zone): void {
            if (OwnerScopeConfigFactory::fromConfig('tax.owner')->enabled) {
                $owner = OwnerContext::resolve();

                if ($owner === null) {
                    if ($zone->owner_type !== null || $zone->owner_id !== null) {
                        throw new AuthorizationException('Cannot write owned tax zones without an owner context.');
                    }
                } else {
                    if ($zone->owner_type === null && $zone->owner_id === null) {
                        if ($zone->exists) {
                            throw new AuthorizationException('Cannot mutate global tax zones without explicit global context.');
                        }

                        if (OwnerScopeConfigFactory::fromConfig('tax.owner')->autoAssignOnCreate) {
                            $zone->assignOwner($owner);
                        }
                    }

                    if (! $zone->belongsToOwner($owner)) {
                        throw new AuthorizationException('Cannot write tax zones outside the current owner scope.');
                    }
                }
            }

            if ($zone->state_id !== null && ($zone->country_id === null
                || ! ModelResolver::stateClass()::query()->whereKey($zone->state_id)->where('country_id', $zone->country_id)->exists())) {
                throw ValidationException::withMessages(['state_id' => 'The state must belong to the selected addressing country.']);
            }

            if ($zone->exists && $zone->isDirty('country_id') && $zone->areas()->exists()) {
                throw ValidationException::withMessages(['country_id' => 'Remove area associations before changing the jurisdiction country.']);
            }

            if (! in_array($zone->jurisdiction_level, ['national', 'state', 'county', 'city', 'district'], true)) {
                throw ValidationException::withMessages(['jurisdiction_level' => 'Select a valid jurisdiction level.']);
            }

            if ($zone->is_additive && ($zone->country_id === null || $zone->is_default)) {
                throw ValidationException::withMessages(['is_additive' => 'An additive jurisdiction must have exactly one country and cannot be the default zone.']);
            }

            if ($zone->is_additive && in_array($zone->jurisdiction_level, ['county', 'city', 'district'], true) && ! $zone->requires_jurisdiction_confirmation) {
                throw ValidationException::withMessages(['requires_jurisdiction_confirmation' => 'Local jurisdictions require an authoritative jurisdiction decision.']);
            }

            self::assertCodeIsUnique($zone);
        });

        static::deleting(static function (TaxZone $zone): void {
            app(CascadeTaxZoneDeletionAction::class)->execute($zone);
        });

        static::saved(static function (): void {
            self::clearResolverCache();
        });

        static::deleted(static function (): void {
            self::clearResolverCache();
        });
    }

    private static function clearResolverCache(): void
    {
        if (! app()->bound(TaxZoneResolverInterface::class)) {
            return;
        }

        $resolver = app(TaxZoneResolverInterface::class);

        if ($resolver instanceof TaxZoneResolverCacheInterface) {
            $resolver->clearCache();
        }
    }

    private static function assertCodeIsUnique(self $zone): void
    {
        $code = (string) $zone->getAttribute('code');

        if ($code === '') {
            return;
        }

        $query = static::query()
            ->withoutOwnerScope()
            ->where('code', $code)
            ->when($zone->exists, fn (Builder $builder): Builder => $builder->whereKeyNot($zone->getKey()));

        if ($zone->owner_type === null && $zone->owner_id === null) {
            $query->whereNull('owner_type')->whereNull('owner_id');
        } else {
            $query->where('owner_type', $zone->owner_type)->where('owner_id', $zone->owner_id);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'code' => 'The tax zone code has already been taken for this owner.',
            ]);
        }
    }
}
