<?php

declare(strict_types=1);

use AIArmada\Addressing\Data\AddressData;

it('accepts google_maps_url', function (): void {
    $data = AddressData::from(['google_maps_url' => 'https://maps.app.goo.gl/test']);
    expect($data->googleMapsUrl)->toBe('https://maps.app.goo.gl/test');
});

it('accepts googleMapsUrl', function (): void {
    $data = AddressData::from(['googleMapsUrl' => 'https://maps.app.goo.gl/test']);
    expect($data->googleMapsUrl)->toBe('https://maps.app.goo.gl/test');
});

it('accepts maps_url', function (): void {
    $data = AddressData::from(['maps_url' => 'https://maps.app.goo.gl/test']);
    expect($data->googleMapsUrl)->toBe('https://maps.app.goo.gl/test');
});

it('accepts navigation_links', function (): void {
    $data = AddressData::from(['navigation_links' => ['foo' => 'bar']]);
    expect($data->navigationLinks)->toBe(['foo' => 'bar']);
});

it('sets empty navigation_links to empty array', function (): void {
    $data = AddressData::from(['line1' => 'Test']);
    expect($data->navigationLinks)->toBe([]);
});

it('converts to array and back preserving nav links', function (): void {
    $original = AddressData::from([
        'line1' => '123 Main St',
        'google_maps_url' => 'https://maps.app.goo.gl/test',
        'navigation_links' => ['apple_maps' => ['url' => 'https://maps.apple.com/test']],
    ]);

    $array = $original->toArray();
    $restored = AddressData::from($array);

    expect($restored->googleMapsUrl)->toBe('https://maps.app.goo.gl/test');
    expect($restored->navigationLinks)->toBe(['apple_maps' => ['url' => 'https://maps.apple.com/test']]);
});

it('drops non-http navigation urls', function (): void {
    $data = AddressData::from([
        'google_maps_url' => 'javascript:alert(1)',
        'navigation_links' => [
            'apple_maps' => ['url' => 'javascript:alert(1)'],
            'foo' => 'bar',
        ],
    ]);

    expect($data->googleMapsUrl)->toBeNull();
    expect($data->navigationLinks)->toBe(['apple_maps' => ['url' => null], 'foo' => 'bar']);
});
