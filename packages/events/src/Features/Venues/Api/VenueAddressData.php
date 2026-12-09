<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Api;

final readonly class VenueAddressData
{
    public function __construct(
        public ?string $line1,
        public ?string $line2,
        public ?string $city,
        public ?string $state,
        public ?string $postcode,
        public ?string $countryCode,
        public ?float $latitude,
        public ?float $longitude,
        public ?string $googlePlaceId,
        public ?string $googleFeatureId,
        public ?string $googleCid,
        public ?string $googleEntityId,
        public ?string $googleMapsUrl,
        public ?string $wazeUrl,
        public ?string $directions,
    ) {}
}
