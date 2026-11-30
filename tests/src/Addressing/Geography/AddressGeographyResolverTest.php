<?php

declare(strict_types=1);

use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Features\Geography\Api\AddressGeographyResolver;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\State;
use Illuminate\Validation\ValidationException;

it('resolves canonical country and state identities from address data', function (): void {
    $country = AddressCountry::factory()->create(['iso2' => 'US']);
    $state = State::factory()->create(['country_id' => $country->id, 'country_code' => 'US', 'code' => 'CA', 'name' => 'California']);
    $resolver = app(AddressGeographyResolver::class);

    $result = $resolver->resolve(new AddressData(countryCode: 'US', state: 'California', postcode: '90210'));

    expect($result->countryId)->toBe($country->id)
        ->and($result->stateId)->toBe($state->id)
        ->and($result->stateCode)->toBe('CA')
        ->and($result->areaIds)->toBeEmpty();

    expect($resolver->resolve(new AddressData(countryId: $country->id, stateId: $state->id))->stateId)->toBe($state->id)
        ->and($resolver->resolve(new AddressData(countryCode: 'US', stateId: $state->id, state: 'US-CA'))->stateCode)->toBe('CA')
        ->and(fn () => $resolver->resolve(new AddressData(countryCode: 'US', stateId: $state->id, state: 'US-NY')))->toThrow(ValidationException::class);
});

it('rejects contradictory country and state identities rather than inferring from postcodes', function (): void {
    $us = AddressCountry::factory()->create(['iso2' => 'US']);
    $ca = AddressCountry::factory()->create(['iso2' => 'CA']);
    $state = State::factory()->create(['country_id' => $ca->id, 'country_code' => 'CA', 'code' => 'ON', 'name' => 'Ontario']);
    $resolver = app(AddressGeographyResolver::class);

    expect(fn () => $resolver->resolve(new AddressData(countryId: $us->id, countryCode: 'CA')))->toThrow(ValidationException::class)
        ->and(fn () => $resolver->resolve(new AddressData(countryId: $us->id, stateId: $state->id)))->toThrow(ValidationException::class)
        ->and($resolver->resolve(new AddressData(countryCode: 'US', postcode: '90210'))->areaIds)->toBeEmpty();
});
