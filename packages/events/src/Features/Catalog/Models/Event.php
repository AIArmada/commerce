<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Models;

use AIArmada\CommerceSupport\Concerns\ParsesPostgresTimestamps;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Events\Concerns\HasStates;
use AIArmada\Events\Data\RegistrationMode;
use AIArmada\Events\Data\ScheduleKind;
use AIArmada\Events\Database\Factories\EventFactory;
use AIArmada\Events\Features\Catalog\Actions\DeleteCatalogScopeDependents;
use AIArmada\Events\Features\Catalog\States\EventStatus\EventStatus as EventStatusState;
use AIArmada\Events\Features\Catalog\States\EventStatus\Published;
use AIArmada\Events\Features\Governance\Api\GovernanceWriteApi;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Events\Platform\RegistersEventMedia;
use AIArmada\Events\Traits\HasContactMethods;
use AIArmada\Events\Traits\HasSocialProfiles;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use AIArmada\Ticketing\Contracts\TicketableInterface;
use AIArmada\Ticketing\Data\PricingMode;
use AIArmada\Ticketing\Features\Passes\Api\PassesApi;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use Carbon\CarbonImmutable;
use Eloquent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string|null $created_by_type
 * @property string|null $created_by_id
 * @property string $title
 * @property string $slug
 * @property string|null $summary
 * @property string|null $description
 * @property string $type
 * @property EventStatusState $status
 * @property string $visibility
 * @property ScheduleKind $schedule_kind
 * @property string $delivery_mode
 * @property string $timezone
 * @property string|null $default_venue_id
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $cancelled_at
 * @property CarbonImmutable|null $postponed_at
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $last_state_change_at
 * @property string|null $status_reason
 * @property string|null $pricing_mode
 * @property string|null $registration_mode
 * @property bool|null $issue_passes_for_free
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, EventOccurrence> $occurrences
 * @property-read Collection<int, EventSession> $sessions
 * @property-read Collection<int, Model> $locations
 * @property-read Collection<int, Model> $facilities
 * @property-read Collection<int, EventInvolvement> $involvements
 * @property-read Collection<int, EventAccessPolicy> $accessPolicies
 * @property-read Collection<int, Model> $registrations
 * @property-read Collection<int, Model> $registrationQuestions
 * @property-read Collection<int, Model> $ticketTypes
 * @property-read Collection<int, Model> $passes
 * @property-read Collection<int, Model> $attendances
 * @property-read Collection<int, EventMaterial> $materials
 * @property-read Collection<int, EventReference> $references
 * @property-read Collection<int, EventLink> $links
 * @property-read Collection<int, EventMedia> $mediaRecords
 * @property-read Collection<int, EventLanguage> $languages
 * @property-read Collection<int, EventAudience> $audiences
 * @property-read Collection<int, EventAudienceProfile> $audienceProfiles
 * @property-read Collection<int, EventEligibilityRule> $eligibilityRules
 * @property-read Collection<int, Model> $classifications
 * @property-read Collection<int, EventTimeExpression> $timeExpressions
 * @property-read Collection<int, EventItinerary> $itineraries
 * @property-read Collection<int, Model> $changeLogs
 * @property-read Collection<int, Model> $updates
 * @property-read Collection<int, Model> $escalations
 * @property-read Collection<int, Model> $seatMaps
 * @property-read Model|Eloquent $owner
 * @property-read Model|Eloquent $createdBy
 */
final class Event extends Model implements HasMedia, TicketableInterface
{
    use HasContactMethods;
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasSocialProfiles;
    use HasStates;
    use HasUuids;
    use InteractsWithMedia, RegistersEventMedia {
        RegistersEventMedia::registerMediaCollections insteadof InteractsWithMedia;
        RegistersEventMedia::registerMediaConversions insteadof InteractsWithMedia;
    }
    use ParsesPostgresTimestamps;

    protected static string $ownerScopeConfigKey = 'events.owner';

    public const DRAFT = 'draft';

    public const PENDING_REVIEW = 'pending_review';

    public const SCHEDULED = 'scheduled';

    public const PUBLISHED = 'published';

    public const DELAYED = 'delayed';

    public const POSTPONED = 'postponed';

    public const RESCHEDULED = 'rescheduled';

    public const CANCELLED = 'cancelled';

    public const COMPLETED = 'completed';

    public const ARCHIVED = 'archived';

    public const VOIDED = 'voided';

    public const EXPIRED = 'expired';

    public const PUBLIC = 'public';

    public const UNLISTED = 'unlisted';

    public const PRIVATE = 'private';

    public const REGISTERED_ONLY = 'registered_only';

    public const ATTENDEES_ONLY = 'attendees_only';

    public const MANAGERS_ONLY = 'managers_only';

    public const INTERNAL = 'internal';

    public const HIDDEN = 'hidden';

    public const DELIVERY_PHYSICAL = 'physical';

    public const DELIVERY_ONLINE = 'online';

    public const DELIVERY_HYBRID = 'hybrid';

    protected $fillable = [
        'title', 'slug', 'summary', 'description',
        'type', 'schedule_kind', 'status', 'visibility', 'delivery_mode',
        'timezone', 'default_venue_id',
        'pricing_mode', 'registration_mode', 'issue_passes_for_free',
        'status_reason',
        'metadata',
    ];

    protected $table = 'events';

    public function delete(): ?bool
    {
        $rejected = new RuntimeException('Model deletion was rejected.');

        try {
            return $this->getConnection()->transaction(function () use ($rejected): ?bool {
                $deleted = parent::delete();

                if ($deleted === false) {
                    throw $rejected;
                }

                return $deleted;
            });
        } catch (RuntimeException $exception) {
            if ($exception === $rejected) {
                return false;
            }

            throw $exception;
        }
    }

    protected static function booted(): void
    {
        static::deleting(function (Event $event): void {
            EventWriteGuard::findOrFail($event, lockForUpdate: true);
            app(DeleteCatalogScopeDependents::class)->deleteForScope('event', (string) $event->getKey(), $event->getMorphClass());
        });
    }

    protected function casts(): array
    {
        return [
            'schedule_kind' => ScheduleKind::class,
            'status' => EventStatusState::class,
            'pricing_mode' => PricingMode::class,
            'registration_mode' => RegistrationMode::class,
            'issue_passes_for_free' => 'boolean',
            'published_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'postponed_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'last_state_change_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    /**
     * @return HasMany<EventOccurrence, $this>
     */
    public function occurrences(): HasMany
    {
        return $this->hasMany(EventOccurrence::class, 'event_id');
    }

    /**
     * @return HasOne<EventOccurrence, $this>
     */
    public function primaryOccurrence(): HasOne
    {
        return $this->hasOne(EventOccurrence::class, 'event_id')
            ->orderBy('starts_at')
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * @return HasMany<EventSession, $this>
     */
    public function sessions(): HasMany
    {
        return $this->hasMany(EventSession::class, 'event_id');
    }

    /**
     * @return HasMany<Model, $this>
     */
    public function locations(): HasMany
    {
        return $this->hasMany(ModelResolver::locationClass(), 'event_id');
    }

    /**
     * @return HasOne<Model, $this>
     */
    public function primaryLocation(): HasOne
    {
        return $this->hasOne(ModelResolver::locationClass(), 'event_id')
            ->whereNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->where('location_role', 'primary')
            ->orderBy('sort_order')
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * @return HasMany<Model, $this>
     */
    public function facilities(): HasMany
    {
        return $this->hasMany(ModelResolver::facilityClass(), 'event_id');
    }

    /**
     * @return HasMany<covariant EventInvolvement, $this>
     */
    public function involvements(): HasMany
    {
        return $this->hasMany(EventInvolvement::class, 'event_id');
    }

    /**
     * @return HasMany<EventAccessPolicy, $this>
     */
    public function accessPolicies(): HasMany
    {
        return $this->hasMany(EventAccessPolicy::class, 'event_id');
    }

    /**
     * @return HasMany<Model, $this>
     */
    public function registrations(): HasMany
    {
        return $this->hasMany(static::registrationModelClass(), 'event_id');
    }

    /**
     * Event-level participant questions. Occurrence and session questions are
     * exposed through their respective relations and resolved by the question
     * resolver when a registration target is known.
     *
     * @return HasMany<Model, $this>
     */
    public function registrationQuestions(): HasMany
    {
        return $this->hasMany(ModelResolver::registrationQuestionClass(), 'event_id')
            ->whereNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * @return MorphMany<Model, $this>
     */
    public function ticketTypes(): MorphMany
    {
        return $this->morphMany(ModelClassGuard::assertModelClass(app(TicketTypeApi::class)->ticketTypeModelClass()), 'ticketable');
    }

    /**
     * @return MorphMany<Model, $this>
     */
    public function passes(): MorphMany
    {
        return $this->morphMany(ModelClassGuard::assertModelClass(app(PassesApi::class)->passModelClass()), 'ticketable');
    }

    public function transferWindowEndsAt(): ?CarbonImmutable
    {
        return null;
    }

    /**
     * @return HasMany<Model, $this>
     */
    public function attendances(): HasMany
    {
        return $this->hasMany(ModelResolver::attendanceClass(), 'event_id');
    }

    /**
     * @return HasMany<EventMaterial, $this>
     */
    public function materials(): HasMany
    {
        return $this->hasMany(EventMaterial::class, 'event_id');
    }

    /**
     * @return HasMany<EventReference, $this>
     */
    public function referenceRecords(): HasMany
    {
        return $this->hasMany(EventReference::class, 'event_id');
    }

    /**
     * @return HasMany<EventLink, $this>
     */
    public function links(): HasMany
    {
        return $this->hasMany(EventLink::class, 'event_id');
    }

    /**
     * @return HasMany<EventMedia, $this>
     */
    public function mediaRecords(): HasMany
    {
        return $this->hasMany(EventMedia::class, 'event_id');
    }

    /**
     * @return HasMany<EventLanguage, $this>
     */
    public function languages(): HasMany
    {
        return $this->hasMany(EventLanguage::class, 'event_id');
    }

    /**
     * @return HasMany<EventAudience, $this>
     */
    public function audiences(): HasMany
    {
        return $this->hasMany(EventAudience::class, 'event_id');
    }

    /**
     * @return HasMany<EventAudienceProfile, $this>
     */
    public function audienceProfiles(): HasMany
    {
        return $this->hasMany(EventAudienceProfile::class, 'event_id');
    }

    /**
     * @return HasMany<EventEligibilityRule, $this>
     */
    public function eligibilityRules(): HasMany
    {
        return $this->hasMany(EventEligibilityRule::class, 'event_id');
    }

    /**
     * @return HasMany<Model, $this>
     */
    public function classifications(): HasMany
    {
        return $this->hasMany(ModelResolver::classificationClass(), 'event_id');
    }

    /**
     * @return HasMany<EventTimeExpression, $this>
     */
    public function timeExpressions(): HasMany
    {
        return $this->hasMany(EventTimeExpression::class, 'event_id');
    }

    /**
     * @return HasMany<EventItinerary, $this>
     */
    public function itineraries(): HasMany
    {
        return $this->hasMany(EventItinerary::class, 'event_id');
    }

    /**
     * @return HasMany<Model, $this>
     */
    public function changeLogs(): HasMany
    {
        return $this->hasMany(ModelResolver::changeLogClass(), 'event_id');
    }

    /**
     * @return HasMany<Model, $this>
     */
    public function updates(): HasMany
    {
        return $this->hasMany(ModelResolver::updateClass(), 'event_id');
    }

    /**
     * @return MorphMany<Model, $this>
     */
    public function seatMaps(): MorphMany
    {
        return $this->morphMany(ModelClassGuard::assertModelClass(app(MapsApi::class)->seatMapModelClass()), 'seatable');
    }

    /**
     * @return HasMany<Model, $this>
     */
    public function submissions(): HasMany
    {
        return $this->hasMany(static::submissionModelClass(), 'event_id');
    }

    /**
     * @return HasOne<Model, $this>
     */
    public function originalSubmission(): HasOne
    {
        return $this->hasOne(static::submissionModelClass(), 'event_id')
            ->orderBy('submitted_at')
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function createdBy(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::PUBLISHED);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePublic(Builder $query): Builder
    {
        return $query->where('visibility', self::PUBLIC);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeFree(Builder $query): Builder
    {
        return $query->where('pricing_mode', PricingMode::Free->value);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeMixed(Builder $query): Builder
    {
        return $query->where('pricing_mode', PricingMode::Mixed->value);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOpenDoor(Builder $query): Builder
    {
        return $query->where('registration_mode', RegistrationMode::None->value);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWithResolvedModes(Builder $query): Builder
    {
        return $query->with(['ticketTypes:id,ticketable_id,ticketable_type,price']);
    }

    protected static function newFactory(): EventFactory
    {
        return EventFactory::new();
    }

    /**
     * @return class-string<Model>
     */
    protected static function registrationModelClass(): string
    {
        return ModelResolver::registrationClass();
    }

    /**
     * @return class-string<Model>
     */
    protected static function submissionModelClass(): string
    {
        return ModelResolver::submissionClass();
    }

    public function isPubliclyVisible(): bool
    {
        return $this->visibility === self::PUBLIC && $this->status instanceof Published;
    }

    public function effectivePricingMode(): PricingMode
    {
        if ($this->pricing_mode !== null) {
            return $this->pricing_mode instanceof PricingMode
                ? $this->pricing_mode
                : PricingMode::from($this->pricing_mode);
        }

        if (! config('events.features.free_only.auto_derive_pricing_from_ticket_types', true)) {
            return PricingMode::Paid;
        }

        /** @var Collection<int, Model> $ticketTypes */
        $ticketTypes = $this->relationLoaded('ticketTypes')
            ? $this->getRelation('ticketTypes')
            : $this->ticketTypes()->get(['id', 'ticketable_id', 'ticketable_type', 'price']);

        if ($ticketTypes->isEmpty()) {
            return PricingMode::Free;
        }

        $hasPaid = $ticketTypes->contains(fn ($t): bool => (int) $t->getAttribute('price') > 0);
        $hasFree = $ticketTypes->contains(fn ($t): bool => (int) $t->getAttribute('price') === 0);

        return match (true) {
            $hasPaid && $hasFree => PricingMode::Mixed,
            $hasPaid => PricingMode::Paid,
            default => PricingMode::Free,
        };
    }

    public function effectiveRegistrationMode(): RegistrationMode
    {
        if ($this->registration_mode !== null) {
            return $this->registration_mode instanceof RegistrationMode
                ? $this->registration_mode
                : RegistrationMode::from($this->registration_mode);
        }

        $default = config('events.features.free_only.default_registration_mode', 'required');

        return RegistrationMode::from($default);
    }

    public function isFree(): bool
    {
        return $this->effectivePricingMode()->isFreeOnly();
    }

    public function requiresRegistration(): bool
    {
        return $this->effectiveRegistrationMode()->isRequired();
    }

    public function isOpenDoor(): bool
    {
        return $this->effectiveRegistrationMode()->isOpenDoor();
    }

    public function shouldIssuePassesForFree(): bool
    {
        $default = (bool) config('events.features.free_only.auto_issue_passes_for_free', true);

        return $this->issue_passes_for_free !== null
            ? (bool) $this->issue_passes_for_free
            : $default;
    }

    public function shareTitle(): string
    {
        return $this->title;
    }

    public function shareUrl(): string
    {
        return URL::route(config('events.shares.route_name', 'events.show'), [$this->slug], true);
    }

    public function shareDescription(): ?string
    {
        return $this->summary;
    }

    public function shareImage(): ?string
    {
        $media = $this->mediaRecords->first();

        return $media?->url;
    }

    /**
     * @return HasMany<Model, $this>
     */
    public function escalations(): HasMany
    {
        return $this->hasMany(ModelResolver::escalationClass(), 'event_id');
    }

    public function resolveEscalations(): void
    {
        app(GovernanceWriteApi::class)->resolveEscalations((string) $this->getKey());
    }
}
