<?php

declare(strict_types=1);

namespace AIArmada\Tax\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Tax\Database\Factories\TaxRateFactory;
use AIArmada\Tax\Persistence\TaxModel;
use AIArmada\Tax\Queries\TaxReferenceLock;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use OwenIt\Auditing\Contracts\Auditable;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Represents a tax rate for a specific zone and tax class.
 *
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $zone_id
 * @property string|null $tax_class
 * @property string $name
 * @property string|null $description
 * @property int|float|null $rate
 * @property bool $is_compound
 * @property bool $is_shipping
 * @property int $priority
 * @property bool $is_active
 * @property CarbonImmutable|null $effective_from
 * @property CarbonImmutable|null $effective_until
 */
class TaxRate extends TaxModel implements Auditable
{
    use HasCommerceAudit;

    /** @use HasFactory<TaxRateFactory> */
    use HasFactory;

    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'tax.owner';

    use LogsCommerceActivity;

    protected $fillable = [
        'zone_id',
        'tax_class',
        'name',
        'description',
        'rate',
        'is_compound',
        'is_shipping',
        'priority',
        'is_active',
        'effective_from',
        'effective_until',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'tax_class' => TaxClass::DEFAULT_SLUG,
        'is_compound' => false,
        'is_shipping' => true,
        'priority' => 0,
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'is_compound' => 'boolean',
            'is_shipping' => 'boolean',
            'priority' => 'integer',
            'is_active' => 'boolean',
            'effective_from' => 'immutable_datetime',
            'effective_until' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $rate): void {
            if ($rate->effective_from !== null && $rate->effective_until !== null && $rate->effective_until <= $rate->effective_from) {
                throw ValidationException::withMessages(['effective_until' => 'The end of a tax rate window must be after its start.']);
            }

            if (! $rate->exists || $rate->isDirty('rate')) {
                $raw = $rate->getAttributes()['rate'] ?? null;

                if (! is_numeric($raw) || ! is_finite((float) $raw) || (float) $raw < 0 || (float) $raw > 10000
                    || abs((float) $raw * 10 - round((float) $raw * 10)) > 0.00000001) {
                    throw new InvalidArgumentException('Tax rate must be between 0 and 10000 basis points with at most one decimal place.');
                }
            }

            if (! OwnerScopeConfigFactory::fromConfig('tax.owner')->enabled) {
                return;
            }

            $owner = OwnerContext::resolve();

            if ($owner === null) {
                if ($rate->owner_type !== null || $rate->owner_id !== null) {
                    throw new AuthorizationException('Cannot write owned tax rates without an owner context.');
                }
            } else {
                if ($rate->owner_type === null && $rate->owner_id === null) {
                    if ($rate->exists) {
                        throw new AuthorizationException('Cannot mutate global tax rates without explicit global context.');
                    }

                    if (OwnerScopeConfigFactory::fromConfig('tax.owner')->autoAssignOnCreate) {
                        $rate->assignOwner($owner);
                    }
                }

                if (! $rate->belongsToOwner($owner)) {
                    throw new AuthorizationException('Cannot write tax rates outside the current owner scope.');
                }
            }
        });
    }

    protected function lockTaxReferences(): void
    {
        if ($this->exists && ! $this->isDirty('zone_id') && ! $this->isDirty('tax_class')) {
            return;
        }

        if (! $this->exists || $this->isDirty('zone_id')) {
            $zoneId = $this->getAttribute('zone_id');

            if ((! is_string($zoneId) && ! is_int($zoneId)) || (string) $zoneId === '') {
                throw new AuthorizationException('Tax zone is not accessible in the current owner scope.');
            }

            TaxReferenceLock::lockZones([(string) $zoneId], $this->getConnectionName());
        }

        if (! $this->exists || $this->isDirty('tax_class')) {
            $taxClass = $this->getAttribute('tax_class');

            if (! is_string($taxClass) || mb_trim($taxClass) === '') {
                throw ValidationException::withMessages([
                    'tax_class' => 'A tax class is required.',
                ]);
            }

            $this->setAttribute('tax_class', TaxClass::canonicalSlug($taxClass));

            if ($this->exists && ! $this->isDirty('tax_class')) {
                return;
            }

            TaxReferenceLock::lockClasses([(string) $this->getAttribute('tax_class')], $this->getConnectionName());
        }
    }

    // =========================================================================
    // STATIC HELPERS
    // =========================================================================

    /**
     * Create a new factory instance for the model.
     */
    protected static function newFactory(): TaxRateFactory
    {
        return TaxRateFactory::new();
    }

    public function getTable(): string
    {
        return (string) config('tax.database.tables.tax_rates', 'tax_rates');
    }

    // =========================================================================
    // RELATIONSHIPS
    // =========================================================================

    /**
     * @return BelongsTo<TaxZone, $this>
     */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(TaxZone::class, 'zone_id');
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
    public function scopeEffectiveAt(Builder $query, ?DateTimeInterface $at = null): Builder
    {
        $at = $at === null ? CarbonImmutable::now('UTC') : CarbonImmutable::instance($at)->utc();

        $instant = self::formatEffectiveInstant($at, $query->getModel()->getConnection()->getDriverName());
        $effectiveFrom = $query->qualifyColumn('effective_from');
        $effectiveUntil = $query->qualifyColumn('effective_until');

        return $query
            ->where(fn (Builder $inner): Builder => $inner->whereNull($effectiveFrom)->orWhere($effectiveFrom, '<=', $instant))
            ->where(fn (Builder $inner): Builder => $inner->whereNull($effectiveUntil)->orWhere($effectiveUntil, '>', $instant));
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForClass(Builder $query, string $taxClass): Builder
    {
        return $query->where('tax_class', $taxClass);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForZone(Builder $query, string $zoneId): Builder
    {
        return $query->where('zone_id', $zoneId);
    }

    // =========================================================================
    // HELPERS
    // =========================================================================

    public function getEffectiveFromAttribute(?string $value): ?CarbonImmutable
    {
        return self::parseEffectiveInstant($value);
    }

    public function getEffectiveUntilAttribute(?string $value): ?CarbonImmutable
    {
        return self::parseEffectiveInstant($value);
    }

    public function setEffectiveFromAttribute(DateTimeInterface | string | null $value): void
    {
        $this->attributes['effective_from'] = $this->normalizeEffectiveInstant($value);
    }

    public function setEffectiveUntilAttribute(DateTimeInterface | string | null $value): void
    {
        $this->attributes['effective_until'] = $this->normalizeEffectiveInstant($value);
    }

    private function normalizeEffectiveInstant(DateTimeInterface | string | null $value): ?string
    {
        $instant = self::parseEffectiveInstant($value);

        return $instant === null ? null : self::formatEffectiveInstant($instant, $this->getConnection()->getDriverName());
    }

    private static function parseEffectiveInstant(DateTimeInterface | string | null $value): ?CarbonImmutable
    {
        if ($value === null || (is_string($value) && mb_trim($value) === '')) {
            return null;
        }

        return $value instanceof DateTimeInterface
            ? CarbonImmutable::instance($value)->utc()
            : CarbonImmutable::parse($value, 'UTC')->utc();
    }

    private static function formatEffectiveInstant(CarbonImmutable $instant, string $driver): string
    {
        return $instant->format($driver === 'pgsql' ? 'Y-m-d H:i:sP' : 'Y-m-d H:i:s');
    }

    public function getRateAttribute(mixed $value): int | float | null
    {
        if ($value === null) {
            return null;
        }

        $rate = (float) $value;

        return floor($rate) === $rate ? (int) $rate : $rate;
    }

    public function requiredRate(): int | float
    {
        return $this->rate ?? throw new LogicException('A tax rate value must be set before calculation.');
    }

    /**
     * Get the rate as a percentage (e.g., 6.00 for 6%).
     */
    public function getRatePercentage(): float
    {
        return $this->requiredRate() / 100;
    }

    /**
     * Get the rate as a decimal (e.g., 0.06 for 6%).
     */
    public function getRateDecimal(): float
    {
        return $this->requiredRate() / 10000;
    }

    /**
     * Calculate tax for an amount.
     */
    public function calculateTax(int $amountInCents): int
    {
        return (int) round($amountInCents * $this->getRateDecimal());
    }

    /**
     * Extract tax from a tax-inclusive amount.
     */
    public function extractTax(int $amountWithTaxInCents): int
    {
        $divisor = 1 + $this->getRateDecimal();
        $amountWithoutTax = $amountWithTaxInCents / $divisor;

        return (int) round($amountWithTaxInCents - $amountWithoutTax);
    }

    /**
     * Get the formatted rate display (e.g., "6.00%").
     */
    public function getFormattedRate(): string
    {
        return number_format($this->getRatePercentage(), is_int($this->requiredRate()) ? 2 : 3) . '%';
    }

    // =========================================================================
    // ACTIVITY LOG
    // =========================================================================

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'rate', 'is_compound', 'is_active'])
            ->logOnlyDirty()
            ->useLogName('tax');
    }
}
