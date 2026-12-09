<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Rules;

use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

final class CityBelongsToCountryAndState implements ValidationRule
{
    public function __construct(private readonly ?string $countryCode, private readonly ?string $stateId) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value) || ! Str::isUuid($value)) {
            $fail('The selected city must be a valid identifier.');

            return;
        }

        if ($this->countryCode === null || mb_trim($this->countryCode) === '') {
            $fail('Select a country before selecting a city.');

            return;
        }

        $valid = app(GeographyAdminApi::class)->cityBelongsToCountryAndState($value, $this->countryCode, $this->stateId);

        if (! $valid) {
            $fail('The selected city must belong to the selected country and state.');
        }
    }
}
