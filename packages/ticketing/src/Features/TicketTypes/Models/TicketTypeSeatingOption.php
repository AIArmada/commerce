<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\TicketTypes\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use AIArmada\Ticketing\Database\Factories\TicketTypeSeatingOptionFactory;
use AIArmada\Ticketing\Support\TicketingOwnerGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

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
 * @property-read SeatSection|null $section
 */
class TicketTypeSeatingOption extends Model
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
        if ($this->seat_section_id === null || ($this->exists && ! $this->isDirty('seat_section_id'))) {
            return parent::save($options);
        }

        $connection = $this->getConnection();
        $section = $this->section();

        if ($section->getRelated()->getConnection() !== $connection) {
            throw new LogicException('Ticket seating option and section must share a database connection.');
        }

        return $connection->transaction(function () use ($section, $options): bool {
            if ($section->lockForUpdate()->first(['id']) === null) {
                throw new AuthorizationException('The section relation is not accessible in the current owner scope.');
            }

            return parent::save($options);
        });
    }

    protected static function booted(): void
    {
        static::saving(function (self $option): void {
            TicketingOwnerGuard::assertRelations($option, [
                ['relation' => 'ticketType', 'required' => true],
                ['relation' => 'section'],
            ]);
        });
    }

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'ticket_type_id',
        'seat_section_id',
        'seat_category',
        'included_quantity',
        'allowed_quantity',
        'metadata',
    ];

    public function getTable(): string
    {
        return config('ticketing.database.tables.ticket_type_seating_options', 'ticket_type_seating_options');
    }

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
     * @return BelongsTo<SeatSection, $this>
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(SeatSection::class, 'seat_section_id');
    }
}
