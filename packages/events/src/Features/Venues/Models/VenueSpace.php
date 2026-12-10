<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Models;

use AIArmada\Events\Database\Factories\VenueSpaceFactory;
use AIArmada\Events\Features\Venues\Actions\DeleteVenueSpaceDependents;
use AIArmada\Events\Features\Venues\Actions\GuardVenueSpaceDeletionAction;
use AIArmada\Events\Traits\HasAddresses;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * @property string $id
 * @property string|null $venue_id
 * @property string $name
 * @property string $slug
 * @property string|null $code
 * @property string|null $space_type
 * @property string|null $level
 * @property string|null $unit_no
 * @property string|null $block
 * @property string|null $wing
 * @property int|null $capacity Default capacity of this shared space definition. Null means unknown and the host app decides the fallback.
 * @property float|null $latitude
 * @property float|null $longitude
 * @property string|null $google_maps_url
 * @property string|null $waze_url
 * @property string|null $map_url
 * @property string|null $directions
 * @property string $status
 * @property string $visibility
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $venue Null for a shared standalone space template.
 * @property-read Collection<int, VenueFacility> $facilities
 * @property-read Collection<int, EventLocation> $eventLocations
 */
final class VenueSpace extends Model
{
    use HasAddresses;
    use HasFactory;
    use HasUuids;

    protected $fillable = [
        'venue_id',
        'name', 'slug', 'code', 'space_type',
        'level', 'unit_no', 'block', 'wing',
        'capacity',
        'status', 'visibility',
        'metadata',
    ];

    protected $table = 'venue_spaces';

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
        static::saving(function (VenueSpace $space): void {
            $space->guardVenueReference();
        });

        static::deleting(function (VenueSpace $space): void {
            app(GuardVenueSpaceDeletionAction::class)->handle($space);
            app(DeleteVenueSpaceDependents::class)->handle($space);
        });
    }

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'latitude' => 'float',
            'longitude' => 'float',
            'metadata' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Venue, $this>
     */
    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class, 'venue_id');
    }

    /**
     * Rows bound to this space only.
     *
     * For a venue-bound space these rows also carry the venue id, so they
     * appear in Venue::facilities too. For a standalone template
     * (venue_id null) the rows carry a null venue id and appear only here.
     *
     * @return HasMany<VenueFacility, $this>
     */
    public function facilities(): HasMany
    {
        return $this->hasMany(VenueFacility::class, 'venue_space_id');
    }

    /**
     * @return HasMany<EventLocation, $this>
     */
    public function eventLocations(): HasMany
    {
        return $this->hasMany(EventLocation::class, 'venue_space_id');
    }

    private function guardVenueReference(): void
    {
        $venueId = $this->getAttribute('venue_id');

        if ($venueId !== null && (! is_string($venueId) || $venueId === '' || ! Str::isUuid($venueId))) {
            throw new InvalidArgumentException('A venue id must be a valid UUID string or null.');
        }

        if ($venueId !== null && ! Venue::query()->whereKey($venueId)->exists()) {
            throw new InvalidArgumentException("Venue [{$venueId}] does not exist.");
        }

        if ($this->exists && $this->isDirty('venue_id') && $this->facilities()->exists()) {
            throw new InvalidArgumentException(
                'VenueSpace venue cannot be changed while facilities are attached. Remove the space facilities first.'
            );
        }
    }

    protected static function newFactory(): VenueSpaceFactory
    {
        return VenueSpaceFactory::new();
    }
}
