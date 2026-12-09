<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Api;

interface VenuesApi
{
    public function venueModelClass(): string;

    public function venueSpaceModelClass(): string;

    public function venuePrimaryAddress(string $venueId): ?VenueAddressData;

    public function locationPrimaryAddress(string $locationId): ?VenueAddressData;

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveVenueSpace(?string $spaceId, array $data, mixed $actor): string;

    public function deleteVenueSpace(string $spaceId, mixed $actor): bool;

    /**
     * @param  list<string>  $spaceIds
     */
    public function deleteVenueSpaces(array $spaceIds, mixed $actor): int;

    /**
     * @param  array<string, mixed>  $data
     */
    public function importVenue(array $data, mixed $actor): string;
}
