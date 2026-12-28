<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Models;

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Traits\HasAddresses;
use AIArmada\CommerceSupport\Persistence\DeletesAtomically;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Contacting\Features\ContactMethods\Concerns\HasContactMethods;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use AIArmada\Contacting\Features\SocialProfiles\Concerns\HasSocialProfiles;
use AIArmada\Events\Database\Factories\VenueFactory;
use AIArmada\Events\Features\Venues\Actions\DeleteVenueDependents;
use AIArmada\Events\Platform\ModelResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * @property string $id
 * @property string|null $parent_venue_id
 * @property string $name
 * @property string $slug
 * @property string $venue_type
 * @property string|null $line1
 * @property string|null $line2
 * @property string|null $city
 * @property string|null $state
 * @property string|null $postcode
 * @property string|null $country_code
 * @property string|null $country
 * @property float|null $latitude
 * @property float|null $longitude
 * @property string|null $google_place_id
 * @property string|null $google_maps_url
 * @property string|null $map_url
 * @property string|null $directions
 * @property CarbonImmutable|null $geocoded_at
 * @property string|null $geocoding_source
 * @property string $status
 * @property string $visibility
 * @property CarbonImmutable|null $verified_at
 * @property CarbonImmutable|null $rejected_at
 * @property CarbonImmutable|null $last_state_change_at
 * @property string|null $verified_by
 * @property-read string|null $phone
 * @property-read string|null $email
 * @property-read string|null $website_url
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $parentVenue
 * @property-read Collection<int, Venue> $childVenues
 *
 * @template TSpace of VenueSpace
 *
 * @property-read Collection<int, TSpace> $spaces
 * @property-read Collection<int, VenueFacility> $facilities
 * @property-read Collection<int, EventLocation> $eventLocations
 */
class Venue extends Model implements HasMedia
{
    use DeletesAtomically;
    use HasAddresses {
        primaryAddress as private primaryAddressRelation;
    }
    use HasContactMethods;
    use HasFactory;
    use HasSocialProfiles;
    use HasUuids;
    use InteractsWithMedia;

    protected $fillable = [
        'parent_venue_id',
        'name', 'slug', 'venue_type',
        'status', 'visibility',
        'verified_at', 'rejected_at', 'last_state_change_at', 'verified_by',
        'metadata',
    ];

    public function getTable(): string
    {
        return $this->table ?? config('events.database.tables.venues', 'venues');
    }

    protected static function booted(): void
    {
        static::deleting(function (Venue $venue): void {
            app(DeleteVenueDependents::class)->handle($venue);
        });
    }

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'geocoded_at' => 'immutable_datetime',
            'verified_at' => 'immutable_datetime',
            'rejected_at' => 'immutable_datetime',
            'last_state_change_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    public function getPhoneAttribute(): ?string
    {
        return $this->resolvePrimaryContactValue('phone');
    }

    public function getEmailAttribute(): ?string
    {
        return $this->resolvePrimaryContactValue('email');
    }

    public function getWebsiteUrlAttribute(): ?string
    {
        return $this->resolvePrimaryContactValue('website');
    }

    public function primaryAddress(?string $type = null): ?Address
    {
        $address = $this->primaryAddressRelation($type);

        if ($address instanceof Address || OwnerContext::isExplicitGlobal()) {
            return $address;
        }

        return OwnerContext::withOwner(null, fn (): ?Address => $this->primaryAddressRelation($type));
    }

    /**
     * @return BelongsTo<Venue, $this>
     */
    public function parentVenue(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_venue_id');
    }

    /**
     * @return HasMany<Venue, $this>
     */
    public function childVenues(): HasMany
    {
        return $this->hasMany(self::class, 'parent_venue_id');
    }

    /**
     * @return HasMany<TSpace, $this>
     */
    public function spaces(): HasMany
    {
        /** @var class-string<TSpace> $spaceClass */
        $spaceClass = ModelResolver::venueSpaceClass();

        return $this->hasMany($spaceClass, 'venue_id');
    }

    /**
     * Venue-wide rows plus rows bound to this venue's spaces.
     *
     * Both shapes carry this venue's id, so they are returned together.
     * Standalone template facilities (venue_id null) are excluded.
     *
     * @return HasMany<VenueFacility, $this>
     */
    public function facilities(): HasMany
    {
        return $this->hasMany(VenueFacility::class, 'venue_id');
    }

    /**
     * @return MorphMany<EventLocation, $this>
     */
    public function eventLocations(): MorphMany
    {
        return $this->morphMany(EventLocation::class, 'locationable');
    }

    private function resolvePrimaryContactValue(string $type): ?string
    {
        $contactMethod = $this->primaryContactMethod($type);

        if (! $contactMethod instanceof ContactMethod && ! OwnerContext::isExplicitGlobal()) {
            $contactMethod = OwnerContext::withOwner(null, fn (): ?ContactMethod => $this->primaryContactMethod($type));
        }

        if (! $contactMethod instanceof ContactMethod) {
            return null;
        }

        $value = $contactMethod->getAttribute('normalized_value') ?? $contactMethod->getAttribute('value');

        if (! is_string($value)) {
            return null;
        }

        $value = mb_trim($value);

        return $value === '' ? null : $value;
    }

    protected static function newFactory(): VenueFactory
    {
        return VenueFactory::new();
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('cover')
            ->useDisk(config('media-library.disk_name'))
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->withResponsiveImages()
            ->singleFile();

        $this->addMediaCollection('gallery')
            ->useDisk(config('media-library.disk_name'))
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->withResponsiveImages();
    }
}
