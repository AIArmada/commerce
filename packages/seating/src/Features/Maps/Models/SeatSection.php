<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Seating\Database\Factories\SeatSectionFactory;
use AIArmada\Seating\Features\Maps\Actions\DeleteSeatSectionDependents;
use AIArmada\Seating\Features\Reservations\Api\ReservationsApi;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * @property string $id
 * @property string $seat_map_id
 * @property string $name
 * @property string $code
 * @property int $sort_order
 * @property int $capacity
 * @property string|null $color
 * @property array<string, mixed>|null $metadata
 */
final class SeatSection extends Model
{
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'seating.owner';

    protected static function newFactory(): SeatSectionFactory
    {
        return SeatSectionFactory::new();
    }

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
        static::deleting(function (self $section): void {
            app(DeleteSeatSectionDependents::class)->handle($section);
        });
    }

    public $incrementing = false;

    protected $keyType = 'string';

    protected $attributes = [
        'sort_order' => 0,
    ];

    protected $table = 'seat_sections';

    protected $fillable = [
        'seat_map_id',
        'name',
        'code',
        'sort_order',
        'capacity',
        'color',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'capacity' => 'integer',
            'metadata' => 'array',
        ];
    }

    /** @return BelongsTo<SeatMap, $this> */
    public function seatMap(): BelongsTo
    {
        return $this->belongsTo(SeatMap::class, 'seat_map_id');
    }

    /** @return HasMany<Seat, $this> */
    public function seats(): HasMany
    {
        return $this->hasMany(Seat::class, 'seat_section_id');
    }

    /** @return HasMany<Model, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(app(ReservationsApi::class)->seatAllocationModelClass(), 'seat_section_id');
    }
}
