<?php

declare(strict_types=1);

use AIArmada\Addressing\Contracts\AddressNavigationLinks;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;

beforeEach(function (): void {
    $this->action = app(AddressNavigationLinks::class);
});

it('uses manual Google Maps URL over generated URLs', function (): void {
    $address = AddressData::from([
        'line1' => '123 Main St',
        'city' => 'KL',
        'countryCode' => 'MY',
        'latitude' => 3.1712,
        'longitude' => 101.6678,
        'google_maps_url' => 'https://maps.app.goo.gl/manual',
    ]);

    $links = $this->action->build($address);

    expect($links)->toBe([
        'google_maps_url' => 'https://maps.app.goo.gl/manual',
        'google_maps_source' => 'manual',
        'links' => [],
    ]);
});

it('uses navigation links when direct URLs are absent', function (): void {
    $address = AddressData::from([
        'line1' => '123 Main St',
        'city' => 'KL',
        'countryCode' => 'MY',
        'navigationLinks' => ['google_maps' => ['url' => 'https://maps.app.goo.gl/nav-link']],
    ]);

    $links = $this->action->build($address);

    expect($links['google_maps_url'])->toBe('https://maps.app.goo.gl/nav-link');
    expect($links['google_maps_source'])->toBe('navigation_links');
});

it('generates Google Maps URL from coordinates', function (): void {
    $address = AddressData::from([
        'line1' => '123 Main St',
        'city' => 'KL',
        'countryCode' => 'MY',
        'latitude' => 3.1712,
        'longitude' => 101.6678,
    ]);

    $links = $this->action->build($address);

    expect($links['google_maps_url'])->toContain('https://www.google.com/maps/search/');
    expect($links['google_maps_url'])->toContain('query=3.1712%2C101.6678');
    expect($links['google_maps_source'])->toBe('generated_coordinates');
});

it('generates google maps url from formatted address', function (): void {
    $address = AddressData::from([
        'formatted' => '123 Main St, KL, 50450, Malaysia',
    ]);

    $links = $this->action->build($address);

    expect($links['google_maps_url'])->toContain('https://www.google.com/maps/search/');
    expect($links['google_maps_url'])->toContain(urlencode('123 Main St, KL, 50450, Malaysia'));
    expect($links['google_maps_source'])->toBe('generated_formatted_address');
});

it('generates google maps url from place id with query and query_place_id', function (): void {
    $address = AddressData::from([
        'line1' => '123 Main St',
        'city' => 'KL',
        'countryCode' => 'MY',
        'latitude' => 3.1712,
        'longitude' => 101.6678,
        'google_place_id' => 'ChIJc6C6R_Ei2jERtP6Y3Y6Y3Y4',
    ]);

    $links = $this->action->build($address);

    expect($links['google_maps_url'])->toContain('https://www.google.com/maps/search/?');
    expect($links['google_maps_url'])->toContain('api=1');
    expect($links['google_maps_url'])->toContain(urlencode('ChIJc6C6R_Ei2jERtP6Y3Y6Y3Y4'));
    expect($links['google_maps_url'])->toContain('query_place_id=');
    expect($links['google_maps_source'])->toBe('generated_place_id');
});

it('builds links from model attributes', function (): void {
    $address = Address::create([
        'line1' => '123 Main St',
        'country_code' => 'MY',
        'latitude' => 3.1712,
        'longitude' => 101.6678,
    ]);

    $links = $this->action->build(AddressData::from($address->attributesToArray()));

    expect($links['google_maps_url'])->toContain('https://www.google.com/maps/search/');
});

it('returns links key with navigation_links data', function (): void {
    $address = AddressData::from([
        'line1' => '123 Main St',
        'navigation_links' => ['grab' => ['url' => 'https://grab.com/dir']],
    ]);

    $links = $this->action->build($address);

    expect($links['links'])->toBe(['grab' => ['url' => 'https://grab.com/dir']]);
});

it('returns null when no usable data exists', function (): void {
    $address = AddressData::from([
        'line1' => 'Unknown',
    ]);

    $links = $this->action->build($address);

    expect($links['google_maps_url'])->toBeNull();
    expect($links['google_maps_source'])->toBeNull();
});

it('does not emit a source for an unusable place ID or invalid coordinates', function (): void {
    $links = $this->action->build(AddressData::from(['google_place_id' => 'place', 'latitude' => 100, 'longitude' => 181]));

    expect($links['google_maps_url'])->toBeNull()
        ->and($links['google_maps_source'])->toBeNull();
});
