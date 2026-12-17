<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Models;

use AIArmada\Addressing\Features\AddressLifecycle\Traits\HasAddresses;
use AIArmada\CommerceSupport\Persistence\DeletesAtomically;
use AIArmada\CommerceSupport\Persistence\SavesAtomically;
use AIArmada\Events\Database\Factories\EventFacilityFactory;
use AIArmada\Events\Features\Venues\Actions\GuardEventFacilityLocationReferenceAction;
use AIArmada\Events\Features\Venues\Actions\GuardEventVenueDeletionAction;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Events\Platform\ScopesByEventOwner;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $event_id
 * @property string|null $event_occurrence_id
 * @property string|null $event_session_id
 * @property string $facility_type_id
 * @property string|null $event_location_id
 * @property string|null $availability
 * @property int|null $quantity
 * @property int|null $capacity
 * @property bool $is_free
 * @property int|null $fee_amount
 * @property string|null $currency
 * @property string|null $location_label
 * @property string|null $notes
 * @property string $visibility
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model $event
 * @property-read Model|null $occurrence
 * @property-read Model|null $session
 * @property-read FacilityType $facilityType
 * @property-read EventLocation|null $eventLocation
 */
final class EventFacility extends Model
{
    use DeletesAtomically;
    use HasAddresses;
    use HasFactory;
    use HasUuids;
    use SavesAtomically;
    use ScopesByEventOwner;

    protected $fillable = [
        'event_id', 'event_occurrence_id', 'event_session_id',
        'facility_type_id', 'event_location_id',
        'availability', 'quantity', 'capacity',
        'is_free', 'fee_amount', 'currency',
        'location_label', 'notes',
        'visibility',
        'metadata',
    ];

    public function getTable(): string
    {
        return $this->table ?? config('events.database.tables.event_facilities', 'event_facilities');
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'capacity' => 'integer',
            'is_free' => 'boolean',
            'fee_amount' => 'integer',
            'metadata' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(ModelResolver::eventClass(), 'event_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function occurrence(): BelongsTo
    {
        return $this->belongsTo(ModelResolver::occurrenceClass(), 'event_occurrence_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function session(): BelongsTo
    {
        return $this->belongsTo(ModelResolver::sessionClass(), 'event_session_id');
    }

    /**
     * @return BelongsTo<FacilityType, $this>
     */
    public function facilityType(): BelongsTo
    {
        return $this->belongsTo(FacilityType::class);
    }

    /**
     * @return BelongsTo<EventLocation, $this>
     */
    public function eventLocation(): BelongsTo
    {
        return $this->belongsTo(EventLocation::class);
    }

    protected function prepareAtomicSave(): void
    {
        app(GuardEventFacilityLocationReferenceAction::class)->handle($this);
    }

    protected function prepareAtomicDelete(): bool
    {
        return app(GuardEventVenueDeletionAction::class)->handle($this);
    }

    protected function performDeleteOnModel(): void
    {
        app(GuardEventVenueDeletionAction::class)->assertIdentity($this);
        parent::performDeleteOnModel();
    }

    protected static function newFactory(): EventFacilityFactory
    {
        return EventFacilityFactory::new();
    }
}
