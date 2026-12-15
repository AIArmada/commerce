<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Drivers\NominatimGeocoder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

uses(SignalsTestCase::class);

it('rejects invalid coordinates without contacting the geocoding provider', function (): void {
    Http::fake();

    expect((new NominatimGeocoder)->reverseGeocode(91, 0))->toBeNull()
        ->and((new NominatimGeocoder)->reverseGeocode(0, INF))->toBeNull();

    Http::assertNothingSent();
});

it('rejects a successful response without address data', function (): void {
    Http::fake(['nominatim.openstreetmap.org/*' => Http::response(['error' => 'No address'], 200)]);

    expect((new NominatimGeocoder)->reverseGeocode(3.14, 101.69))->toBeNull();
});

it('returns null for a not found response', function (): void {
    Http::fake(['nominatim.openstreetmap.org/*' => Http::response(['error' => 'Unable to geocode'], 404)]);

    expect((new NominatimGeocoder)->reverseGeocode(3.14, 101.69))->toBeNull();
});

it('throws on rate limited and server error responses', function (): void {
    Http::fake(['nominatim.openstreetmap.org/*' => Http::response([], 429)]);
    config()->set('signals.features.geolocation.reverse_geocode.rate_limit_per_second', 0);

    expect(fn () => (new NominatimGeocoder)->reverseGeocode(3.14, 101.69))->toThrow(RequestException::class);

    Http::fake(['nominatim.openstreetmap.org/*' => Http::response([], 503)]);

    expect(fn () => (new NominatimGeocoder)->reverseGeocode(3.14, 101.69))->toThrow(RequestException::class);
});

it('throws on connection failures', function (): void {
    Http::fake(static function (): void {
        throw new ConnectionException('Connection failed.');
    });
    config()->set('signals.features.geolocation.reverse_geocode.rate_limit_per_second', 0);

    expect(fn () => (new NominatimGeocoder)->reverseGeocode(3.14, 101.69))->toThrow(ConnectionException::class);
});

it('rate limits provider calls per second', function (): void {
    Http::fake(['nominatim.openstreetmap.org/*' => Http::response(['address' => ['country_code' => 'my', 'country' => 'Malaysia'], 'display_name' => 'Malaysia'], 200)]);
    config()->set('signals.features.geolocation.reverse_geocode.rate_limit_per_second', 1);

    expect((new NominatimGeocoder)->reverseGeocode(3.14, 101.69))->not->toBeNull()
        ->and(fn () => (new NominatimGeocoder)->reverseGeocode(3.15, 101.7))->toThrow(RuntimeException::class, 'rate limit');
});
