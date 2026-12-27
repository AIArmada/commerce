<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\AddressFormatting\Actions;

use AIArmada\Addressing\Contracts\AddressNavigationLinks;
use AIArmada\Addressing\Data\AddressData;

final readonly class BuildAddressNavigationLinksAction implements AddressNavigationLinks
{
    /**
     * @return array{
     *     google_maps_url: string|null,
     *     google_maps_source: string|null,
     *     links: array<string, mixed>
     * }
     */
    public function build(AddressData $address): array
    {
        $data = AddressData::from($address->toArray());

        return [
            'google_maps_url' => $this->googleMapsUrl($data),
            'google_maps_source' => $this->googleMapsSource($data),
            'links' => $data->navigationLinks,
        ];
    }

    private function googleMapsUrl(AddressData $data): ?string
    {
        if ($data->googleMapsUrl !== null) {
            return $data->googleMapsUrl;
        }

        $manual = data_get($data->navigationLinks, 'google_maps.url');

        if (is_string($manual) && $manual !== '') {
            return $manual;
        }

        if ($data->googlePlaceId !== null) {
            $query = $this->coordinateQuery($data) ?? $data->formatted ?? $data->line1;

            if ($query !== null) {
                return 'https://www.google.com/maps/search/?' . http_build_query([
                    'api' => '1',
                    'query' => $query,
                    'query_place_id' => $data->googlePlaceId,
                ]);
            }
        }

        if (($coordinateQuery = $this->coordinateQuery($data)) !== null) {
            return 'https://www.google.com/maps/search/?' . http_build_query([
                'api' => '1',
                'query' => $coordinateQuery,
            ]);
        }

        if ($data->formatted !== null) {
            return 'https://www.google.com/maps/search/?' . http_build_query([
                'api' => '1',
                'query' => $data->formatted,
            ]);
        }

        return null;
    }

    private function coordinateQuery(AddressData $data): ?string
    {
        if ($data->latitude === null || $data->longitude === null
            || ! is_finite($data->latitude) || ! is_finite($data->longitude)
            || abs($data->latitude) > 90 || abs($data->longitude) > 180) {
            return null;
        }

        return $data->latitude . ',' . $data->longitude;
    }

    private function googleMapsSource(AddressData $data): ?string
    {
        if ($data->googleMapsUrl !== null) {
            return 'manual';
        }

        if (data_get($data->navigationLinks, 'google_maps.url') !== null) {
            return 'navigation_links';
        }

        if ($data->googlePlaceId !== null && ($this->coordinateQuery($data) ?? $data->formatted ?? $data->line1) !== null) {
            return 'generated_place_id';
        }

        if ($this->coordinateQuery($data) !== null) {
            return 'generated_coordinates';
        }

        if ($data->formatted !== null) {
            return 'generated_formatted_address';
        }

        return null;
    }
}
