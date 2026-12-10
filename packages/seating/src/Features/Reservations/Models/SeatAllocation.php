<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Reservations\Models;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Seating\Database\Factories\SeatAllocationFactory;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use InvalidArgumentException;

/**
 * @property string $id
 * @property string|null $seat_id
 * @property string|null $seat_section_id
 * @property string|null $allocated_to_type
 * @property string|null $allocated_to_id
 * @property string|null $reference
 * @property CarbonImmutable|null $allocated_at
 * @property CarbonImmutable|null $released_at
 * @property CarbonImmutable|null $revoked_at
 * @property string|null $released_by_type
 * @property string|null $released_by_id
 * @property string $status
 * @property array<string, mixed>|null $metadata
 */
final class SeatAllocation extends Model
{
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'seating.owner';

    protected static function newFactory(): SeatAllocationFactory
    {
        return SeatAllocationFactory::new();
    }

    protected static function booted(): void
    {
        static::creating(function (SeatAllocation $allocation): void {
            if ($allocation->seat_id === null && $allocation->seat_section_id === null) {
                throw new InvalidArgumentException('An allocation requires a seat or a section.');
            }

            if (($allocation->allocated_to_type === null) !== ($allocation->allocated_to_id === null)) {
                throw new InvalidArgumentException('Allocated-to type and id must both be present or both be null.');
            }

            $maps = app(MapsApi::class);
            $seatClass = ModelClassGuard::assertModelClass($maps->seatModelClass());
            $seatSectionClass = ModelClassGuard::assertModelClass($maps->seatSectionModelClass());

            if ($allocation->seat_id !== null && ! $seatClass::query()->whereKey($allocation->seat_id)->exists()) {
                throw new InvalidArgumentException('The allocation references a seat that does not exist in the current scope.');
            }

            if ($allocation->seat_section_id !== null && ! $seatSectionClass::query()->whereKey($allocation->seat_section_id)->exists()) {
                throw new InvalidArgumentException('The allocation references a section that does not exist in the current scope.');
            }
        });
    }

    public $incrementing = false;

    protected $keyType = 'string';

    protected $attributes = [
        'status' => 'active',
    ];

    protected $table = 'seat_allocations';

    protected $fillable = [
        'seat_id',
        'seat_section_id',
        'allocated_to_type',
        'allocated_to_id',
        'reference',
        'allocated_at',
        'released_at',
        'revoked_at',
        'released_by_type',
        'released_by_id',
        'status',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'allocated_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** @return BelongsTo<Model, $this> */
    public function seat(): BelongsTo
    {
        return $this->belongsTo(app(MapsApi::class)->seatModelClass(), 'seat_id');
    }

    /** @return BelongsTo<Model, $this> */
    public function seatSection(): BelongsTo
    {
        return $this->belongsTo(app(MapsApi::class)->seatSectionModelClass(), 'seat_section_id');
    }

    public function allocatedTo(): MorphTo
    {
        return $this->morphTo('allocated_to', 'allocated_to_type', 'allocated_to_id');
    }

    public function releasedBy(): MorphTo
    {
        return $this->morphTo('released_by', 'released_by_type', 'released_by_id');
    }
}
