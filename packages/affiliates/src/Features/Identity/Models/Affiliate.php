<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Models;

use AIArmada\Affiliates\Data\AffiliateData;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\RegistrationApprovalMode;
use AIArmada\Affiliates\Events\AffiliateActivated;
use AIArmada\Affiliates\Events\AffiliateCreated;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionReportingReader;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader;
use AIArmada\Affiliates\Features\Conversions\Api\BalanceReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionHistoryReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAccountingReader;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutHoldReader;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutMethodReader;
use AIArmada\Affiliates\States\Active;
use AIArmada\Affiliates\States\AffiliateStatus;
use AIArmada\Affiliates\States\Pending;
use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\PublicHandle;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Contacting\Data\SocialProfileData;
use AIArmada\Contacting\Features\ContactMethods\Api\ContactMethodsApi;
use AIArmada\Contacting\Features\SocialProfiles\Api\SocialProfilesApi;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;
use OwenIt\Auditing\Contracts\Auditable;
use Spatie\ModelStates\HasStates;

/**
 * @property string $id
 * @property string $code
 * @property string $handle
 * @property string $name
 * @property string|null $description
 * @property AffiliateStatus $status
 * @property string $registration_approval_mode
 * @property CommissionType $commission_type
 * @property int $commission_rate
 * @property string $currency
 * @property string|null $purpose
 * @property string|null $parent_affiliate_id
 * @property string|null $rank_id
 * @property int $network_depth
 * @property int $direct_downline_count
 * @property int $total_downline_count
 * @property string|null $default_voucher_code
 * @property string|null $payout_terms
 * @property string|null $tracking_domain
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property array<string, mixed>|null $metadata
 * @property CarbonInterface|null $activated_at
 * @property CarbonInterface|null $deactivated_at
 * @property CarbonInterface|null $paused_at
 * @property CarbonInterface|null $identity_sealed_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read string|null $contact_email Alias for the primary email contact method
 * @property-read string|null $website_url Alias for the primary website contact method
 * @property-read Affiliate|null $parent
 * @property-read Collection<int, Affiliate> $children
 * @property-read Model|null $owner
 */
class Affiliate extends Model implements Auditable
{
    use HasCommerceAudit;
    use HasOwner {
        scopeForOwner as baseScopeForOwner;
    }
    use HasOwnerScopeConfig;
    use HasStates;
    use HasUuids;
    use LogsCommerceActivity;

    protected static string $ownerScopeConfigKey = 'affiliates.owner';

    public const string PURPOSE_GENERAL = 'general';

    private ?string $pendingContactEmail = null;

    private bool $contactEmailDirty = false;

    private ?string $pendingWebsiteUrl = null;

    private bool $websiteUrlDirty = false;

    private bool $pendingCreatedEvent = false;

    private bool $pendingActivatedEvent = false;

    protected $fillable = [
        'code',
        'handle',
        'name',
        'description',
        'status',
        'registration_approval_mode',
        'commission_type',
        'commission_rate',
        'currency',
        'purpose',
        'parent_affiliate_id',
        'rank_id',
        'network_depth',
        'direct_downline_count',
        'total_downline_count',
        'default_voucher_code',
        'payout_terms',
        'tracking_domain',
        'contact_email',
        'website_url',
        'metadata',
        'activated_at',
        'deactivated_at',
        'paused_at',
    ];

    public function getAuditInclude(): array
    {
        return [
            'code',
            'handle',
            'name',
            'description',
            'status',
            'commission_type',
            'commission_rate',
            'currency',
            'purpose',
            'parent_affiliate_id',
            'rank_id',
            'network_depth',
            'direct_downline_count',
            'total_downline_count',
            'default_voucher_code',
            'payout_terms',
            'tracking_domain',
            'owner_type',
            'owner_id',
            'activated_at',
            'deactivated_at',
            'paused_at',
            'identity_sealed_at',
        ];
    }

    public function lifecycleReference(): AffiliateLifecycleReference
    {
        return new AffiliateLifecycleReference((string) $this->getKey(), $this->owner_type, $this->owner_id === null ? null : (string) $this->owner_id);
    }

    public function toData(): AffiliateData
    {
        return new AffiliateData(
            id: (string) $this->getKey(),
            code: (string) $this->code,
            name: (string) $this->name,
            status: $this->status->getValue(),
            commissionType: ($this->commission_type ?? CommissionType::Percentage)->value,
            commissionRate: (int) $this->commission_rate,
            currency: (string) $this->currency,
            defaultVoucherCode: $this->default_voucher_code,
            metadata: $this->metadata,
        );
    }

    protected $table = 'affiliates';

    /**
     * @return BelongsTo<self, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_affiliate_id');
    }

    /**
     * @return HasMany<self, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_affiliate_id');
    }

    /**
     * @return MorphMany<Model, $this>
     */
    public function contactMethods(): MorphMany
    {
        /** @var class-string<Model> $modelClass */
        $modelClass = app(ContactMethodsApi::class)->contactMethodModelClass();

        return $this->morphMany($modelClass, 'contactable');
    }

    /**
     * @return MorphMany<Model, $this>
     */
    public function socialProfiles(): MorphMany
    {
        /** @var class-string<Model> $modelClass */
        $modelClass = app(SocialProfilesApi::class)->socialProfileModelClass();

        return $this->morphMany($modelClass, 'socialable');
    }

    /** @param ContactMethodData|array<array-key, mixed> $data */
    public function addContactMethod(ContactMethodData | array $data): Model
    {
        $created = app(ContactMethodsApi::class)->createContactMethod(
            $this->getMorphClass(),
            (string) $this->getKey(),
            $data instanceof ContactMethodData ? $data->toArray() : $data,
        );

        /** @var class-string<Model> $modelClass */
        $modelClass = app(ContactMethodsApi::class)->contactMethodModelClass();

        return $modelClass::query()->findOrFail($created->id);
    }

    /** @param SocialProfileData|array<array-key, mixed> $data */
    public function addSocialProfile(SocialProfileData | array $data): Model
    {
        $created = app(SocialProfilesApi::class)->createSocialProfile(
            $this->getMorphClass(),
            (string) $this->getKey(),
            $data instanceof SocialProfileData ? $data->toArray() : $data,
        );

        /** @var class-string<Model> $modelClass */
        $modelClass = app(SocialProfilesApi::class)->socialProfileModelClass();

        return $modelClass::query()->findOrFail($created->id);
    }

    public function routeNotificationForMail(): ?string
    {
        $email = $this->contact_email;

        return is_string($email) && $email !== '' ? $email : null;
    }

    public function canRequestPayout(?string $currency = null): bool
    {
        if (! $this->canReceivePayout()) {
            return false;
        }

        if (app(PayoutHoldReader::class)->hasActive((string) $this->getKey())) {
            return false;
        }

        return app(BalanceReader::class)->canRequestPayout((string) $this->getKey(), $currency);
    }

    public function isActive(): bool
    {
        return $this->status instanceof Active;
    }

    public function isOpenPending(): bool
    {
        return $this->status instanceof Pending
            && RegistrationApprovalMode::tryFrom((string) $this->registration_approval_mode) === RegistrationApprovalMode::Open;
    }

    public function canBeAttributed(): bool
    {
        return $this->isActive() || $this->isOpenPending();
    }

    public function canReceivePayout(): bool
    {
        return $this->isActive() && ! $this->isPaused() && ! $this->isDeactivated();
    }

    public function isDeactivated(): bool
    {
        return $this->deactivated_at !== null;
    }

    public function isPaused(): bool
    {
        return $this->paused_at !== null;
    }

    public function scopeForOwner(Builder $query, Model | string | null $owner = OwnerContext::CURRENT, bool $includeGlobal = false): Builder
    {
        if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            return $query;
        }

        $includeGlobal = $includeGlobal && OwnerScopeConfigFactory::fromConfig('affiliates.owner')->includeGlobal;

        /** @var Builder<static> $scoped */
        $scoped = $this->baseScopeForOwner($query, $owner, $includeGlobal);

        return $scoped;
    }

    public function scopeWhereCommercialPurpose(Builder $query): Builder
    {
        $column = $query->getModel()->qualifyColumn('purpose');

        return $query->where(static function (Builder $nested) use ($column): void {
            $nested->whereNull($column)->whereRaw(new IdentifierExpression('LOWER(TRIM(%s)) = ?', [$column]), [self::PURPOSE_GENERAL], 'or');
        });
    }

    public function isCommercialPurpose(): bool
    {
        $purpose = $this->getAttribute('purpose');

        return $purpose === null || (is_string($purpose) && mb_strtolower(mb_trim($purpose, ' ')) === self::PURPOSE_GENERAL);
    }

    protected static function booted(): void
    {
        self::saving(function (self $affiliate): void {
            if ($affiliate->exists && ! $affiliate->isDirty('handle')) {
                return;
            }

            $provided = $affiliate->getAttribute('handle');
            if (! $affiliate->exists && ($provided === null || $provided === '')) {
                $affiliate->handle = PublicHandle::generate($affiliate->name);
            } else {
                Validator::make(['handle' => $provided], ['handle' => ['required', 'string']])->validate();
                if (! config('affiliates.handles.allow_custom', true)) {
                    throw ValidationException::withMessages(['handle' => 'Custom handles are disabled.']);
                }
                $affiliate->handle = PublicHandle::normalize($provided);
            }

            Validator::make(['handle' => $affiliate->handle], ['handle' => [
                ...PublicHandle::rules(),
                Rule::unique($affiliate->getTable(), 'handle')->ignore($affiliate->getKey()),
            ]])->validate();
        });

        self::creating(function (self $affiliate): void {
            if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
                return;
            }

            if ($affiliate->owner_id !== null) {
                return;
            }

            if (! OwnerScopeConfigFactory::fromConfig('affiliates.owner')->autoAssignOnCreate) {
                return;
            }

            $owner = OwnerContext::resolve();

            if ($owner) {
                $affiliate->owner_type = $owner->getMorphClass();
                $affiliate->owner_id = $owner->getKey();
            }
        });

        self::created(function (self $affiliate): void {
            $affiliate->pendingCreatedEvent = true;
        });

        self::updating(function (self $affiliate): void {
            if ($affiliate->isDirty('identity_sealed_at') && $affiliate->getRawOriginal('identity_sealed_at') !== null) {
                throw new LogicException('The identity seal is permanent.');
            }

            if ($affiliate->isDirty('registration_approval_mode')) {
                throw new LogicException('The registration approval mode is immutable after creation.');
            }

            if ($affiliate->isDirty('status') && $affiliate->status instanceof Active && $affiliate->activated_at === null) {
                $affiliate->activated_at = CarbonImmutable::now();
            }
        });

        self::updated(function (self $affiliate): void {
            if ($affiliate->wasChanged('status') && $affiliate->status instanceof Active) {
                $affiliate->pendingActivatedEvent = true;
            }
        });

        self::saved(function (self $affiliate): void {
            $created = $affiliate->pendingCreatedEvent;
            $activated = $affiliate->pendingActivatedEvent;
            $affiliate->pendingCreatedEvent = false;
            $affiliate->pendingActivatedEvent = false;

            $affiliate->syncPendingContacts();

            $connection = $affiliate->getConnection();

            if ($created) {
                $reference = $affiliate->lifecycleReference();
                $connection->afterCommit(static fn () => AffiliateCreated::dispatch($reference));
            }

            if ($activated) {
                $reference = $affiliate->lifecycleReference();
                $connection->afterCommit(static fn () => AffiliateActivated::dispatch($reference));
            }
        });

        self::deleting(function (self $affiliate): void {
            if ($affiliate->identity_sealed_at !== null
                || app(ConversionHistoryReader::class)->hasAffiliateHistory((string) $affiliate->getKey(), spl_object_id($affiliate->getConnection()))
                || app(PayoutAccountingReader::class)->hasAffiliateHistory((string) $affiliate->getKey(), spl_object_id($affiliate->getConnection()))
                || app(AttributionReportingReader::class)->hasAffiliateHistory((string) $affiliate->getKey(), spl_object_id($affiliate->getConnection()))
                || app(TrackingLinkReader::class)->hasRecords((string) $affiliate->getKey())
                || app(BalanceReader::class)->hasRecords((string) $affiliate->getKey())
                || app(PayoutMethodReader::class)->hasRecords((string) $affiliate->getKey())
                || app(PayoutHoldReader::class)->hasRecords((string) $affiliate->getKey())
                || $affiliate->children()->exists()) {
                throw new LogicException('Affiliate removal must preserve history and clean up owned records through the affiliate removal action.');
            }

            app(ContactMethodsApi::class)->deleteContactMethodsForEntity($affiliate->getMorphClass(), (string) $affiliate->getKey());
            app(SocialProfilesApi::class)->deleteSocialProfilesForEntity($affiliate->getMorphClass(), (string) $affiliate->getKey());
        });
    }

    /**
     * @return Attribute<string|null, never>
     */
    protected function contactEmail(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->resolveContactEmail(),
        );
    }

    /**
     * @return Attribute<string|null, never>
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->resolveContactEmail(),
        );
    }

    /**
     * @return Attribute<string|null, never>
     */
    protected function websiteUrl(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->resolveWebsiteUrl(),
        );
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => AffiliateStatus::class,
            'commission_type' => CommissionType::class,
            'network_depth' => 'integer',
            'direct_downline_count' => 'integer',
            'total_downline_count' => 'integer',
            'metadata' => 'array',
            'activated_at' => 'immutable_datetime',
            'deactivated_at' => 'immutable_datetime',
            'paused_at' => 'immutable_datetime',
            'identity_sealed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function getLoggableAttributes(): array
    {
        return $this->getAuditInclude();
    }

    protected function getActivityLogName(): string
    {
        return 'affiliates';
    }

    private function resolveContactEmail(): ?string
    {
        if ($this->contactEmailDirty) {
            return $this->pendingContactEmail;
        }

        return OwnerContext::withOwner($this->owner, function (): ?string {
            $contactMethod = $this->contactMethods()
                ->where('type', 'email')
                ->where('purpose', 'general')
                ->orderByDesc('is_primary')
                ->orderBy('sort_order')
                ->first();

            return $this->cleanString($contactMethod?->getAttribute('normalized_value') ?? $contactMethod?->getAttribute('value'));
        });
    }

    private function resolveWebsiteUrl(): ?string
    {
        if ($this->websiteUrlDirty) {
            return $this->pendingWebsiteUrl;
        }

        return OwnerContext::withOwner($this->owner, function (): ?string {
            $contactMethod = $this->contactMethods()
                ->where('type', 'website')
                ->where('purpose', 'general')
                ->orderByDesc('is_primary')
                ->orderBy('sort_order')
                ->first();

            return $this->cleanString($contactMethod?->getAttribute('normalized_value') ?? $contactMethod?->getAttribute('value'));
        });
    }

    private function syncPendingContacts(): void
    {
        $changes = [];

        if ($this->contactEmailDirty) {
            $changes['email'] = $this->pendingContactEmail;
        }

        if ($this->websiteUrlDirty) {
            $changes['website'] = $this->pendingWebsiteUrl;
        }

        if ($changes === []) {
            return;
        }

        OwnerContext::withOwner($this->owner, fn () => app(ContactMethodsApi::class)->replaceGeneralContactMethods($this->getMorphClass(), (string) $this->getKey(), $changes));

        $this->pendingContactEmail = null;
        $this->contactEmailDirty = false;
        $this->pendingWebsiteUrl = null;
        $this->websiteUrlDirty = false;
    }

    public function setContactEmailAttribute(mixed $value): void
    {
        $this->pendingContactEmail = $this->cleanString($value);
        $this->contactEmailDirty = true;
    }

    public function setEmailAttribute(mixed $value): void
    {
        $this->setContactEmailAttribute($value);
    }

    public function setWebsiteUrlAttribute(mixed $value): void
    {
        $this->pendingWebsiteUrl = $this->cleanString($value);
        $this->websiteUrlDirty = true;
    }

    private function cleanString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_scalar($value)) {
            return null;
        }

        $trimmed = mb_trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
