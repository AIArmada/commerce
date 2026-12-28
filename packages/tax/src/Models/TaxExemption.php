<?php

declare(strict_types=1);

namespace AIArmada\Tax\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Tax\Actions\Exemption\ApproveExemptionAction;
use AIArmada\Tax\Actions\Exemption\ExpireExemptionAction;
use AIArmada\Tax\Actions\Exemption\MarkExemptionUnderReviewAction;
use AIArmada\Tax\Actions\Exemption\RejectExemptionAction;
use AIArmada\Tax\Actions\Exemption\RevokeExemptionAction;
use AIArmada\Tax\Database\Factories\TaxExemptionFactory;
use AIArmada\Tax\Persistence\TaxModel;
use AIArmada\Tax\Queries\TaxReferenceLock;
use AIArmada\Tax\States\TaxExemptionState\ApprovedState;
use AIArmada\Tax\States\TaxExemptionState\PendingState;
use AIArmada\Tax\States\TaxExemptionState\RejectedState;
use AIArmada\Tax\States\TaxExemptionState\TaxExemptionState;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OwenIt\Auditing\Contracts\Auditable;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\ModelStates\HasStates;

/**
 * Represents a tax exemption for a customer or entity.
 *
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string|null $exemptable_id
 * @property string|null $exemptable_type
 * @property string|null $tax_zone_id
 * @property string $reason
 * @property string|null $certificate_number
 * @property string|null $document_path
 * @property TaxExemptionState $status
 * @property string|null $rejection_reason
 * @property CarbonInterface|null $verified_at
 * @property CarbonInterface|null $starts_at
 * @property CarbonInterface|null $expires_at
 * @property CarbonInterface|null $revoked_at
 * @property-read TaxZone|null $taxZone
 * @property-read Model|null $exemptable
 */
class TaxExemption extends TaxModel implements Auditable
{
    use HasCommerceAudit;

    /** @use HasFactory<TaxExemptionFactory> */
    use HasFactory;

    use HasOwner;
    use HasOwnerScopeConfig;
    use HasStates;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'tax.owner';

    use LogsCommerceActivity;

    protected $fillable = [
        'exemptable_id',
        'exemptable_type',
        'tax_zone_id',
        'reason',
        'certificate_number',
        'document_path',
        'status',
        'rejection_reason',
        'verified_at',
        'starts_at',
        'expires_at',
        'revoked_at',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [];

    protected function casts(): array
    {
        return [
            'status' => TaxExemptionState::class,
            'verified_at' => 'immutable_datetime',
            'starts_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    protected function guardSave(): void
    {
        if ($this->starts_at !== null && $this->expires_at !== null && $this->expires_at->lessThanOrEqualTo($this->starts_at)) {
            throw ValidationException::withMessages([
                'expires_at' => 'The exemption expiry must be after its start date.',
            ]);
        }

        if ($this->exemptable_id !== null) {
            $this->exemptable_id = (string) $this->exemptable_id;
        }

        $exemptableClass = null;

        if (is_string($this->exemptable_type) && mb_trim($this->exemptable_type) !== '') {
            $exemptableClass = Relation::getMorphedModel($this->exemptable_type) ?? $this->exemptable_type;

            if (is_a($exemptableClass, Model::class, true)) {
                $this->exemptable_type = (string) Relation::getMorphAlias($exemptableClass);
            }
        }

        $config = OwnerScopeConfigFactory::forModelClass($this::class);
        $owner = null;

        if ($config->enabled) {
            $owner = OwnerContext::resolveConfigured($config);

            if ($owner === null) {
                if ($this->getAttribute($config->ownerTypeColumn) !== null || $this->getAttribute($config->ownerIdColumn) !== null) {
                    throw new AuthorizationException('Cannot write owned tax exemptions without an owner context.');
                }

                OwnerContext::assertResolvedOrExplicitGlobal($owner);
            } elseif ($this->getAttribute($config->ownerTypeColumn) === null && $this->getAttribute($config->ownerIdColumn) === null) {
                if ($this->exists) {
                    throw new AuthorizationException('Cannot mutate global tax exemptions without explicit global context.');
                }

                if ($config->autoAssignOnCreate) {
                    $this->assignOwner($owner);
                }
            }

            if ($owner !== null && ! $this->belongsToOwner($owner)) {
                throw new AuthorizationException('Cannot write tax exemptions outside the current owner scope.');
            }
        }

        if (
            $this->exemptable_id !== null
            && is_string($this->exemptable_type)
            && $this->exemptable_type !== ''
            && (
                $this->isDirty('exemptable_type')
                || $this->isDirty('exemptable_id')
                || ! $this->exists
            )
        ) {
            if ($exemptableClass === null) {
                throw new InvalidArgumentException('Exemptable type must resolve to an Eloquent model.');
            }

            if (! is_a($exemptableClass, Model::class, true)) {
                if (class_exists($exemptableClass) || ! str_contains($exemptableClass, '\\')) {
                    throw new InvalidArgumentException('Exemptable type must resolve to an Eloquent model.');
                }

                return;
            }

            if (! $config->enabled && ! Schema::hasTable((new $exemptableClass)->getTable())) {
                return;
            }

            if (in_array(HasUuids::class, class_uses_recursive($exemptableClass), true)
                && ! Str::isUuid($this->exemptable_id)) {
                throw new AuthorizationException('The exemptable entity does not exist.');
            }

            $ownerScoped = in_array(HasOwner::class, class_uses_recursive($exemptableClass), true)
                && (! method_exists($exemptableClass, 'ownerScopeConfig') || $exemptableClass::ownerScopeConfig()->enabled);

            if ($ownerScoped && $config->enabled) {
                OwnerWriteGuard::findOrFailForOwner(
                    modelClass: $exemptableClass,
                    id: $this->exemptable_id,
                    owner: $owner,
                    includeGlobal: $config->includeGlobal,
                    message: 'Exemptable entity is not accessible in the current owner scope.',
                );
            } elseif (! $exemptableClass::query()->whereKey($this->exemptable_id)->exists()) {
                throw new AuthorizationException('The exemptable entity does not exist.');
            }
        }
    }

    protected function locksPersistedRowOnSave(): bool
    {
        return false;
    }

    protected function lockTaxReferences(): void
    {
        $this->guardSave();

        if ($this->exists && ! $this->isDirty('tax_zone_id')) {
            return;
        }

        $zoneId = $this->getAttribute('tax_zone_id');

        if ($zoneId === null || $zoneId === '') {
            return;
        }

        if (! is_string($zoneId) && ! is_int($zoneId)) {
            throw new AuthorizationException('Tax zone is not accessible in the current owner scope.');
        }

        TaxReferenceLock::lockZones([(string) $zoneId], $this->getConnectionName());
    }

    /**
     * Create a new factory instance for the model.
     */
    protected static function newFactory(): TaxExemptionFactory
    {
        return TaxExemptionFactory::new();
    }

    public function getTable(): string
    {
        return (string) config('tax.database.tables.tax_exemptions', 'tax_exemptions');
    }

    /**
     * The exemptable entity (Customer, User, etc.).
     *
     * @return MorphTo<Model, $this>
     */
    public function exemptable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The tax zone this exemption applies to (null = all zones).
     *
     * @return BelongsTo<TaxZone, $this>
     */
    public function taxZone(): BelongsTo
    {
        return $this->belongsTo(TaxZone::class, 'tax_zone_id');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query, ?DateTimeInterface $at = null): Builder
    {
        $now = $at === null ? CarbonImmutable::now() : CarbonImmutable::instance($at)->utc();

        return $query->where('status', ApprovedState::$name)
            ->where(function ($q) use ($now): void {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>=', $now);
            })
            ->where(function ($q) use ($now): void {
                $q->whereNull('starts_at')
                    ->orWhere('starts_at', '<=', $now);
            });
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeExpiringWithin(Builder $query, int $days): Builder
    {
        $now = CarbonImmutable::now();

        return $query->approved()
            ->whereNotNull('expires_at')
            ->where('expires_at', '>=', $now)
            ->where('expires_at', '<=', $now->addDays($days));
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', PendingState::$name);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', ApprovedState::$name);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeRejected(Builder $query): Builder
    {
        return $query->where('status', RejectedState::$name);
    }

    /**
     * Scope to exemptions for a specific zone (or all zones).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForZone(Builder $query, ?string $zoneId): Builder
    {
        return $query->where(function (Builder $builder) use ($zoneId): void {
            $builder->whereNull('tax_zone_id');

            if ($zoneId !== null) {
                $builder->orWhere('tax_zone_id', $zoneId);
            }
        });
    }

    public function isActive(?DateTimeInterface $at = null): bool
    {
        if (! $this->status instanceof ApprovedState) {
            return false;
        }

        $now = $at === null ? CarbonImmutable::now() : CarbonImmutable::instance($at)->utc();

        if ($this->starts_at && $this->starts_at > $now) {
            return false;
        }

        if ($this->expires_at && $this->expires_at < $now) {
            return false;
        }

        return true;
    }

    public function isExpired(?DateTimeInterface $at = null): bool
    {
        $now = $at === null ? CarbonImmutable::now() : CarbonImmutable::instance($at)->utc();

        return $this->expires_at !== null && $this->expires_at < $now;
    }

    public function isPending(): bool
    {
        return $this->status instanceof PendingState;
    }

    public function isApproved(): bool
    {
        return $this->status instanceof ApprovedState;
    }

    public function isRejected(): bool
    {
        return $this->status instanceof RejectedState;
    }

    /**
     * Check if exemption applies to a specific zone.
     */
    public function appliesToZone(?string $zoneId): bool
    {
        if ($this->tax_zone_id === null) {
            return true;
        }

        return $this->tax_zone_id === $zoneId;
    }

    public function approve(): self
    {
        return app(ApproveExemptionAction::class)->execute($this);
    }

    public function reject(string $reason): self
    {
        return app(RejectExemptionAction::class)->execute($this, $reason);
    }

    public function markUnderReview(): self
    {
        return app(MarkExemptionUnderReviewAction::class)->execute($this);
    }

    public function revoke(): self
    {
        return app(RevokeExemptionAction::class)->execute($this);
    }

    public function expire(): self
    {
        return app(ExpireExemptionAction::class)->execute($this);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['reason', 'status', 'verified_at', 'starts_at', 'expires_at'])
            ->logOnlyDirty()
            ->useLogName('tax');
    }
}
