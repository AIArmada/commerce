<?php

declare(strict_types=1);

namespace AIArmada\Pricing\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\FormatsMoney;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Pricing\Actions\ClearOtherDefaultPriceLists;
use AIArmada\Pricing\Actions\DeletePriceListChildren;
use AIArmada\Pricing\Actions\RestorePriceListFromAudit;
use AIArmada\Pricing\Queries\OwnerScopedPricingReference;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use OwenIt\Auditing\Contracts\Auditable;
use OwenIt\Auditing\Models\Audit;
use RuntimeException;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Represents a price list (e.g., Retail, Wholesale, VIP).
 *
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string $currency
 * @property int $priority
 * @property bool $is_default
 * @property bool $is_active
 * @property CarbonImmutable|null $deactivated_at
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 */
final class PriceList extends Model implements Auditable
{
    private const CUSTOMER_MODEL = 'AIArmada\\Customers\\Models\\Customer';

    private const SEGMENT_MODEL = 'AIArmada\\Customers\\Features\\Segmentation\\Models\\Segment';

    use FormatsMoney;
    use HasCommerceAudit;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;
    use LogsCommerceActivity;

    protected static string $ownerScopeConfigKey = 'pricing.owner';

    protected $table = 'price_lists';

    protected $fillable = [
        'name',
        'slug',
        'description',
        'currency',
        'priority',
        'is_default',
        'is_active',
        'deactivated_at',
        'customer_id',
        'segment_id',
        'starts_at',
        'ends_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'priority' => 'integer',
        'is_default' => 'boolean',
        'is_active' => 'boolean',
        'deactivated_at' => 'immutable_datetime',
        'starts_at' => 'immutable_datetime',
        'ends_at' => 'immutable_datetime',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'currency' => 'MYR',
        'priority' => 0,
        'is_default' => false,
        'is_active' => true,
    ];

    /** @param array<string, mixed> $options */
    public function save(array $options = []): bool
    {
        return $this->transactionalWrite(fn (): bool => parent::save($options)) === true;
    }

    public function delete(): ?bool
    {
        return $this->transactionalWrite(fn (): ?bool => parent::delete());
    }

    /** @param Audit $audit */
    public function restoreToAuditState($audit, bool $old = true): bool
    {
        return app(RestorePriceListFromAudit::class)->handle($this, $audit, $old);
    }

    /** @param Closure(): (bool|null) $write */
    private function transactionalWrite(Closure $write): ?bool
    {
        $cancelled = new RuntimeException('Price list write was cancelled.');

        try {
            return $this->getConnection()->transaction(function () use ($write, $cancelled): ?bool {
                $result = $write();

                if ($result === false) {
                    throw $cancelled;
                }

                return $result;
            });
        } catch (RuntimeException $exception) {
            if ($exception !== $cancelled) {
                throw $exception;
            }

            return false;
        }
    }

    /**
     * @return HasMany<Price, $this>
     */
    public function prices(): HasMany
    {
        return $this->hasMany(Price::class);
    }

    /**
     * Price tiers associated with this price list.
     *
     * @return HasMany<PriceTier, $this>
     */
    public function tiers(): HasMany
    {
        return $this->hasMany(PriceTier::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query, ?CarbonImmutable $now = null): Builder
    {
        $now ??= CarbonImmutable::now();

        return $query->where('is_active', true)
            ->whereNull('deactivated_at')
            ->where(function ($q) use ($now): void {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now);
            })
            ->where(function ($q) use ($now): void {
                $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now);
            });
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeDefault(Builder $query): Builder
    {
        return $query->where('is_default', true);
    }

    public function activate(): void
    {
        $this->is_active = true;
        $this->deactivated_at = null;
    }

    public function deactivate(): void
    {
        $this->is_active = false;
        $this->deactivated_at ??= CarbonImmutable::now();
    }

    public function isActive(): bool
    {
        if (! $this->is_active || $this->deactivated_at !== null) {
            return false;
        }

        $now = CarbonImmutable::now();

        if ($this->starts_at && $this->starts_at > $now) {
            return false;
        }

        if ($this->ends_at && $this->ends_at < $now) {
            return false;
        }

        return true;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'priority', 'is_active', 'deactivated_at', 'starts_at', 'ends_at'])
            ->logOnlyDirty()
            ->useLogName('pricing');
    }

    /**
     * @return array<int, string>
     */
    public function getAuditInclude(): array
    {
        return [
            'owner_type',
            'owner_id',
            'name',
            'slug',
            'description',
            'currency',
            'priority',
            'is_default',
            'is_active',
            'deactivated_at',
            'starts_at',
            'ends_at',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (PriceList $priceList): void {
            if (! OwnerScopeConfigFactory::fromConfig('pricing.owner')->enabled) {
                return;
            }

            $owner = OwnerContext::resolve();

            if ($owner !== null && ! $priceList->belongsToOwner($owner)) {
                throw new AuthorizationException('Cannot update price lists outside the current owner scope.');
            }
        });

        static::saving(function (PriceList $priceList): void {
            if ($priceList->starts_at !== null && $priceList->ends_at !== null && $priceList->starts_at > $priceList->ends_at) {
                throw new InvalidArgumentException('Price list starts_at must not be after ends_at.');
            }

            $owner = null;

            if (OwnerScopeConfigFactory::fromConfig('pricing.owner')->enabled) {
                $hasOwnerType = $priceList->owner_type !== null;
                $hasOwnerId = $priceList->owner_id !== null;

                if ($hasOwnerType !== $hasOwnerId) {
                    throw new InvalidArgumentException('Invalid owner columns: owner_type and owner_id must be both set or both null.');
                }

                $owner = OwnerContext::resolve();

                if ($owner === null) {
                    if ($priceList->owner_type !== null || $priceList->owner_id !== null) {
                        throw new AuthorizationException('Cannot write owned price lists without an owner context.');
                    }
                } else {
                    if (
                        ! $priceList->exists
                        && $priceList->owner_type === null
                        && $priceList->owner_id === null
                        && OwnerScopeConfigFactory::fromConfig('pricing.owner')->autoAssignOnCreate
                    ) {
                        $priceList->assignOwner($owner);
                    }

                    if (
                        ($priceList->owner_type !== null || $priceList->owner_id !== null)
                        && ! $priceList->belongsToOwner($owner)
                    ) {
                        throw new AuthorizationException('Cannot write price lists outside the current owner scope.');
                    }
                }

                self::validateOwnerScopedReferences($priceList);
            }

            if ($priceList->is_default) {
                (new ClearOtherDefaultPriceLists)->execute($priceList);
            }
        });

        static::deleting(function (PriceList $priceList): void {
            if (OwnerScopeConfigFactory::fromConfig('pricing.owner')->enabled) {
                $owner = OwnerContext::resolve();

                if ($owner === null) {
                    if ($priceList->owner_type !== null || $priceList->owner_id !== null) {
                        throw new AuthorizationException('Cannot delete owned price lists without an owner context.');
                    }
                } elseif (! $priceList->belongsToOwner($owner)) {
                    throw new AuthorizationException('Cannot delete price lists outside the current owner scope.');
                }
            }

            (new DeletePriceListChildren)->execute($priceList);
        });
    }

    private static function validateOwnerScopedReferences(self $priceList): void
    {
        self::validateOwnerScopedReference($priceList, 'customer_id', self::CUSTOMER_MODEL);
        self::validateOwnerScopedReference($priceList, 'segment_id', self::SEGMENT_MODEL);
    }

    private static function validateOwnerScopedReference(self $priceList, string $attribute, string $modelClass): void
    {
        $value = $priceList->getAttribute($attribute);

        if ($value === null) {
            return;
        }

        if (! is_string($value) || $value === '') {
            throw new AuthorizationException(sprintf('%s must reference an accessible owner-scoped record.', $attribute));
        }

        OwnerScopedPricingReference::assertAccessible($modelClass, $value, $priceList->owner_type, $priceList->owner_id, $attribute, true);
    }
}
