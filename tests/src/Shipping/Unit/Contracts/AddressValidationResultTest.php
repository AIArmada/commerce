<?php

declare(strict_types=1);

use AIArmada\Shipping\Contracts\AddressValidationResult;
use AIArmada\Shipping\Data\AddressData;

it('creates valid result', function (): void {
    $result = new AddressValidationResult(valid: true);

    expect($result->valid)->toBeTrue();
    expect($result->isValid())->toBeTrue();
    expect($result->correctedAddress)->toBeNull();
    expect($result->warnings)->toBe([]);
    expect($result->errors)->toBe([]);
});

it('creates invalid result with errors', function (): void {
    $result = new AddressValidationResult(
        valid: false,
        errors: ['Invalid postal code', 'Unknown city'],
    );

    expect($result->valid)->toBeFalse();
    expect($result->isValid())->toBeFalse();
    expect($result->errors)->toBe(['Invalid postal code', 'Unknown city']);
    expect($result->hasErrors())->toBeTrue();
});

it('creates a valid corrected result with warnings and no errors', function (): void {
    $corrected = new AddressData(
        name: 'John Doe',
        phone: '123456789',
        line1: '123 Corrected Street',
        postcode: '50001',
        country: 'MY',
    );

    $result = new AddressValidationResult(
        valid: true,
        correctedAddress: $corrected,
        warnings: ['Address may be residential', 'Postal code format adjusted'],
    );

    expect($result->hasCorrectedAddress())->toBeTrue();
    expect($result->correctedAddress)->toBe($corrected);
    expect($result->correctedAddress->line1)->toBe('123 Corrected Street');
    expect($result->valid)->toBeTrue();
    expect($result->isValid())->toBeTrue();
    expect($result->hasWarnings())->toBeTrue();
    expect($result->warnings)->toBe(['Address may be residential', 'Postal code format adjusted']);
    expect($result->hasErrors())->toBeFalse();
});
