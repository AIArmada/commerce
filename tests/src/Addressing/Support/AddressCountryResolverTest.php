<?php

declare(strict_types=1);

use AIArmada\Addressing\Contracts\CountryLinkSeeder;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Support\AddressCountryResolver;

beforeEach(function (): void {
    $this->seedCountry('MY');
    app(CountryLinkSeeder::class)->execute();
    $this->resolver = app(AddressCountryResolver::class);
});

it('resolves country identity, names and timezone and rejects unsupported inputs', function (): void {
    $country = AddressCountry::query()->where('iso2', 'MY')->firstOrFail();

    expect($this->resolver->resolve($country)->is($country))->toBeTrue()
        ->and($this->resolver->resolveId($country->id))->toBe($country->id)
        ->and($this->resolver->resolve('my')?->id)->toBe($country->id);

    expect($this->resolver->timezoneFor($country->id))->toBe('Asia/Kuala_Lumpur')
        ->and($this->resolver->resolve(null))->toBeNull()
        ->and($this->resolver->resolve('Neverland'))->toBeNull();

    expect($this->resolver->resolve('Malaysia')?->id)->toBe($country->id)
        ->and($this->resolver->resolve('malaysia')?->id)->toBe($country->id);
});
