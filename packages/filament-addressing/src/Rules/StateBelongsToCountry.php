<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Rules;

use AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

final class StateBelongsToCountry implements ValidationRule
{
    public function __construct(private readonly ?string $countryCode) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value) || ! Str::isUuid($value)) {
            $fail('The selected state must be a valid identifier.');

            return;
        }

        if ($this->countryCode === null || mb_trim($this->countryCode) === '') {
            $fail('Select a country before selecting a state or federal territory.');

            return;
        }

        $valid = app(GeographyAdminApi::class)->stateBelongsToCountry($value, $this->countryCode);

        if (! $valid) {
            $fail('The selected state or federal territory must belong to the selected country.');
        }
    }
}
