<?php

declare(strict_types=1);

namespace AIArmada\Shipping\Features\Shipments\Actions;

use AIArmada\Addressing\Contracts\AddressValidator;
use AIArmada\Addressing\Data\AddressData as AddressingAddressData;
use AIArmada\Shipping\Data\AddressData;
use AIArmada\Shipping\Features\Shipments\Api\ValidateDestination;

final readonly class ValidateDestinationAddress implements ValidateDestination
{
    /**
     * @return array<string, string> Field name to violation message; empty when shippable or unchecked.
     */
    public function validate(AddressData $destination): array
    {
        if (! interface_exists(AddressValidator::class) || ! app()->bound(AddressValidator::class)) {
            return [];
        }

        return app(AddressValidator::class)->validate(AddressingAddressData::from([
            'line1' => $destination->line1,
            'line2' => $destination->line2,
            'city' => $destination->city,
            'state' => $destination->state,
            'postcode' => $destination->postcode,
            'countryCode' => $destination->country,
        ]));
    }
}
