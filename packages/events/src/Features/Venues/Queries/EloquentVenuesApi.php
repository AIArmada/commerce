<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Queries;

use AIArmada\Events\Features\Venues\Actions\ImportVenueAction;
use AIArmada\Events\Features\Venues\Actions\ManageVenueSpaceAction;
use AIArmada\Events\Features\Venues\Api\VenueAddressData;
use AIArmada\Events\Features\Venues\Api\VenuesApi;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Features\Venues\Models\Venue;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Database\Eloquent\Model;

final readonly class EloquentVenuesApi implements VenuesApi
{
    public function __construct(
        private ManageVenueSpaceAction $venueSpaces,
        private ImportVenueAction $importVenue,
    ) {}

    public function venueModelClass(): string
    {
        return ModelResolver::venueClass();
    }

    public function venueSpaceModelClass(): string
    {
        return ModelResolver::venueSpaceClass();
    }

    public function venuePrimaryAddress(string $venueId): ?VenueAddressData
    {
        $venueClass = ModelResolver::venueClass();
        $venue = $venueClass::query()->whereKey($venueId)->first();

        if (! $venue instanceof Venue) {
            return null;
        }

        $address = $venue->primaryAddress();

        return $address !== null ? $this->addressData($address) : null;
    }

    public function locationPrimaryAddress(string $locationId): ?VenueAddressData
    {
        $locationClass = ModelResolver::locationClass();
        $location = $locationClass::query()->whereKey($locationId)->first();

        if (! $location instanceof EventLocation) {
            return null;
        }

        $address = $location->primaryAddress();

        return $address !== null ? $this->addressData($address) : null;
    }

    public function saveVenueSpace(?string $spaceId, array $data, mixed $actor): string
    {
        return (string) $this->venueSpaces->save($spaceId, $data, $actor)->getKey();
    }

    public function deleteVenueSpace(string $spaceId, mixed $actor): bool
    {
        return $this->venueSpaces->delete($spaceId, $actor);
    }

    public function deleteVenueSpaces(array $spaceIds, mixed $actor): int
    {
        return $this->venueSpaces->deleteMany($spaceIds, $actor);
    }

    public function importVenue(array $data, mixed $actor): string
    {
        return (string) $this->importVenue->handle(null, $data, $actor)->getKey();
    }

    private function addressData(Model $address): VenueAddressData
    {
        $metadata = $address->getAttribute('metadata');
        $directions = is_array($metadata) ? ($metadata['directions'] ?? null) : null;

        return new VenueAddressData(
            line1: self::stringOrNull($address->getAttribute('line1')),
            line2: self::stringOrNull($address->getAttribute('line2')),
            city: self::stringOrNull($address->getAttribute('city')),
            state: self::stringOrNull($address->getAttribute('state')),
            postcode: self::stringOrNull($address->getAttribute('postcode')),
            countryCode: self::stringOrNull($address->getAttribute('country_code')),
            latitude: self::floatOrNull($address->getAttribute('latitude')),
            longitude: self::floatOrNull($address->getAttribute('longitude')),
            googlePlaceId: self::stringOrNull($address->getAttribute('google_place_id')),
            googleFeatureId: self::stringOrNull($address->getAttribute('google_feature_id')),
            googleCid: self::stringOrNull($address->getAttribute('google_cid')),
            googleEntityId: self::stringOrNull($address->getAttribute('google_entity_id')),
            googleMapsUrl: self::stringOrNull($address->getAttribute('google_maps_url')),
            wazeUrl: self::stringOrNull($address->getAttribute('waze_url')),
            directions: is_string($directions) ? $directions : null,
        );
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function floatOrNull(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
