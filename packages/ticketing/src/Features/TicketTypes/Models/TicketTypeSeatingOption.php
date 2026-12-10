<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\TicketTypes\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use AIArmada\Ticketing\Database\Factories\TicketTypeSeatingOptionFactory;
use AIArmada\Ticketing\Features\TicketTypes\Actions\GuardTicketSectionReferenceAction;
use AIArmada\Ticketing\Support\TicketingOwnerGuard;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $ticket_type_id
 * @property string|null $seat_section_id
 * @property string|null $seat_category
 * @property int|null $included_quantity
 * @property int|null $allowed_quantity
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read TicketType $ticketType
 * @property-read Model|null $section
 */
final class TicketTypeSeatingOption extends Model
{
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'ticketing.owner';

    protected static function newFactory(): TicketTypeSeatingOptionFactory
    {
        return TicketTypeSeatingOptionFactory::new();
    }

    /** @param array<string, mixed> $options */
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(function () use ($options): bool {
            $this->prepareAtomicSave();

            return parent::save($options);
        });
    }

    protected function prepareAtomicSave(): void
    {
        app(GuardTicketSectionReferenceAction::class)->handle($this);
    }

    protected static function booted(): void
    {
        static::saving(function (self $option): void {
            TicketingOwnerGuard::assertRelations($option, [
                ['name' => 'ticketType', 'relation' => $option->ticketType(), 'required' => true],
                ['name' => 'section', 'relation' => $option->section()],
            ]);
        });
    }

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'ticket_type_seating_options';

    protected $fillable = [
        'ticket_type_id',
        'seat_section_id',
        'seat_category',
        'included_quantity',
        'allowed_quantity',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'included_quantity' => 'integer',
            'allowed_quantity' => 'integer',
            'metadata' => 'array',
        ];
    }

    /**
     * @return BelongsTo<TicketType, $this>
     */
    public function ticketType(): BelongsTo
    {
        return $this->belongsTo(TicketType::class);
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(app(MapsApi::class)->seatSectionModelClass(), 'seat_section_id');
    }
}
