<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Models;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Database\Factories\EventRegistrationItemFactory;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Events\Platform\ScopesByEventOwner;
use AIArmada\Ticketing\Features\Passes\Api\PassesApi;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $event_registration_id
 * @property string|null $event_id
 * @property string|null $event_occurrence_id
 * @property string|null $event_session_id
 * @property string|null $ticket_type_id
 * @property int $quantity
 * @property int $unit_price
 * @property int $total_price
 * @property string $currency
 * @property string|null $external_order_item_id
 * @property string|null $external_order_item_type
 * @property string $status
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model $event
 * @property-read Model|null $occurrence
 * @property-read Model|null $session
 */
final class EventRegistrationItem extends Model
{
    use HasFactory;
    use HasUuids;
    use ScopesByEventOwner;

    protected $fillable = [
        'event_registration_id',
        'event_id', 'event_occurrence_id', 'event_session_id',
        'ticket_type_id',
        'quantity', 'unit_price', 'total_price', 'currency',
        'external_order_item_id', 'external_order_item_type',
        'status',
        'metadata',
    ];

    protected $attributes = [
        'status' => 'pending',
    ];

    protected $table = 'event_registration_items';

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'integer',
            'total_price' => 'integer',
            'metadata' => 'array',
        ];
    }

    /** @return BelongsTo<Model, $this> */
    public function event(): BelongsTo
    {
        /** @var class-string<Model> $modelClass */
        $modelClass = ModelResolver::eventClass();

        return $this->belongsTo($modelClass, 'event_id');
    }

    /** @return BelongsTo<Model, $this> */
    public function occurrence(): BelongsTo
    {
        /** @var class-string<Model> $modelClass */
        $modelClass = ModelResolver::occurrenceClass();

        return $this->belongsTo($modelClass, 'event_occurrence_id');
    }

    /** @return BelongsTo<Model, $this> */
    public function session(): BelongsTo
    {
        /** @var class-string<Model> $modelClass */
        $modelClass = ModelResolver::sessionClass();

        return $this->belongsTo($modelClass, 'event_session_id');
    }

    /** @return BelongsTo<EventRegistration, $this> */
    public function registration(): BelongsTo
    {
        return $this->belongsTo(EventRegistration::class, 'event_registration_id');
    }

    protected static function eventOwnerRelation(): string
    {
        return 'registration.event';
    }

    /** @return BelongsTo<Model, $this> */
    public function ticketType(): BelongsTo
    {
        return $this->belongsTo(ModelClassGuard::assertModelClass(app(TicketTypeApi::class)->ticketTypeModelClass()), 'ticket_type_id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function externalOrderItem(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return HasMany<Model, $this> */
    public function passes(): HasMany
    {
        return $this->hasMany(ModelClassGuard::assertModelClass(app(PassesApi::class)->passModelClass()), 'registration_id', 'event_registration_id')
            ->where('registration_type', (new EventRegistration)->getMorphClass())
            ->where('ticket_type_id', $this->ticket_type_id);
    }

    protected static function newFactory(): EventRegistrationItemFactory
    {
        return EventRegistrationItemFactory::new();
    }
}
