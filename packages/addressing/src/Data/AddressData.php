<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Data;

use InvalidArgumentException;

final readonly class AddressData
{
    /**
     * @param  array<array-key, mixed>  $components
     * @param  array<array-key, mixed>  $metadata
     * @param  array<array-key, mixed>  $navigationLinks
     * @param  array<string, string|null>  $areaAssignments
     */
    public function __construct(
        public ?string $line1 = null,
        public ?string $line2 = null,
        public ?string $line3 = null,
        public ?string $label = null,
        public ?string $city = null,
        public ?string $state = null,
        public ?string $postcode = null,
        public ?string $country = null,
        public ?string $countryCode = null,
        public ?string $formatted = null,
        public ?float $latitude = null,
        public ?float $longitude = null,
        public array $components = [],
        public array $metadata = [],
        public ?string $googleMapsUrl = null,
        public ?string $wazeUrl = null,
        public array $navigationLinks = [],
        public ?string $googlePlaceId = null,
        public ?string $googleFeatureId = null,
        public ?string $googleCid = null,
        public ?string $googleEntityId = null,
        public ?string $countryId = null,
        public ?string $stateId = null,
        public ?string $cityId = null,
        public array $areaAssignments = [],
    ) {}

    /** @param array<array-key, mixed> $data */
    public static function from(array $data): self
    {
        $mapped = AddressAliasMap::normalize($data);

        return new self(
            line1: self::stringOrNull($mapped['line1'] ?? null),
            line2: self::stringOrNull($mapped['line2'] ?? null),
            line3: self::stringOrNull($mapped['line3'] ?? null),
            label: self::stringOrNull($mapped['label'] ?? null),
            city: self::stringOrNull($mapped['city'] ?? null),
            state: self::stringOrNull($mapped['state'] ?? null),
            postcode: self::stringOrNull($mapped['postcode'] ?? null),
            country: self::stringOrNull($mapped['country'] ?? null),
            countryCode: self::upperStringOrNull($mapped['countryCode'] ?? null),
            formatted: self::stringOrNull($mapped['formatted'] ?? null),
            latitude: self::floatOrNull($mapped['latitude'] ?? null),
            longitude: self::floatOrNull($mapped['longitude'] ?? null),
            components: isset($mapped['components']) && is_array($mapped['components']) ? $mapped['components'] : [],
            metadata: isset($mapped['metadata']) && is_array($mapped['metadata']) ? $mapped['metadata'] : [],
            googleMapsUrl: self::navigationUrlOrNull($mapped['googleMapsUrl'] ?? null),
            wazeUrl: self::navigationUrlOrNull($mapped['wazeUrl'] ?? null),
            navigationLinks: self::navigationLinksOrEmpty($mapped['navigationLinks'] ?? null),
            googlePlaceId: self::stringOrNull($mapped['googlePlaceId'] ?? null),
            googleFeatureId: self::stringOrNull($mapped['googleFeatureId'] ?? null),
            googleCid: self::stringOrNull($mapped['googleCid'] ?? null),
            googleEntityId: self::stringOrNull($mapped['googleEntityId'] ?? null),
            countryId: self::stringOrNull($mapped['countryId'] ?? null),
            stateId: self::stringOrNull($mapped['stateId'] ?? null),
            cityId: self::stringOrNull($mapped['cityId'] ?? null),
            areaAssignments: self::areaAssignments($mapped['areaAssignments'] ?? []),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'line1' => $this->line1,
            'line2' => $this->line2,
            'line3' => $this->line3,
            'label' => $this->label,
            'city' => $this->city,
            'state' => $this->state,
            'postcode' => $this->postcode,
            'country' => $this->country,
            'countryCode' => $this->countryCode,
            'formatted' => $this->formatted,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'components' => $this->components,
            'metadata' => $this->metadata,
            'googleMapsUrl' => $this->googleMapsUrl,
            'wazeUrl' => $this->wazeUrl,
            'navigationLinks' => $this->navigationLinks,
            'googlePlaceId' => $this->googlePlaceId,
            'googleFeatureId' => $this->googleFeatureId,
            'googleCid' => $this->googleCid,
            'googleEntityId' => $this->googleEntityId,
            'countryId' => $this->countryId,
            'stateId' => $this->stateId,
            'cityId' => $this->cityId,
            'areaAssignments' => $this->areaAssignments,
        ];
    }

    /**
     * Return the persisted address fields using the model's snake_case names.
     *
     * @return array<string, mixed>
     */
    public function toModelAttributes(): array
    {
        return [
            'country_id' => $this->countryId,
            'state_id' => $this->stateId,
            'city_id' => $this->cityId,
            'label' => $this->label,
            'line1' => $this->line1,
            'line2' => $this->line2,
            'line3' => $this->line3,
            'city' => $this->city,
            'state' => $this->state,
            'postcode' => $this->postcode,
            'country' => $this->country,
            'country_code' => $this->countryCode,
            'formatted_address' => $this->formatted,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'components' => $this->components,
            'metadata' => $this->metadata,
            'google_maps_url' => $this->googleMapsUrl,
            'waze_url' => $this->wazeUrl,
            'navigation_links' => $this->navigationLinks,
            'google_place_id' => $this->googlePlaceId,
            'google_feature_id' => $this->googleFeatureId,
            'google_cid' => $this->googleCid,
            'google_entity_id' => $this->googleEntityId,
        ];
    }

    /** @return array<string, string|null> */
    private static function areaAssignments(mixed $value): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException('Address area assignments must be a role-to-ID map.');
        }

        foreach ($value as $role => $id) {
            if (! is_string($role) || ($id !== null && ! is_string($id))) {
                throw new InvalidArgumentException('Address area assignments must be a role-to-ID map.');
            }
        }

        return $value;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = mb_trim((string) $value);

        return $value === '' ? null : $value;
    }

    private static function upperStringOrNull(mixed $value): ?string
    {
        $value = self::stringOrNull($value);

        return $value === null ? null : mb_strtoupper($value);
    }

    private static function floatOrNull(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            return null;
        }

        return is_finite((float) $value) ? (float) $value : null;
    }

    private static function navigationUrlOrNull(mixed $value): ?string
    {
        return (new NormalizeNavigationUrl)->normalize(self::stringOrNull($value));
    }

    /**
     * @return array<string, mixed>
     */
    private static function navigationLinksOrEmpty(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $normalizer = new NormalizeNavigationUrl;

        foreach ($value as $key => $link) {
            if (is_array($link) && array_key_exists('url', $link)) {
                $value[$key]['url'] = is_string($link['url']) || $link['url'] === null
                    ? $normalizer->normalize($link['url'])
                    : null;
            }
        }

        return $value;
    }
}
