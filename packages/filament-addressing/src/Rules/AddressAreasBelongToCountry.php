<?php

declare(strict_types=1);

namespace AIArmada\FilamentAddressing\Rules;

use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

final class AddressAreasBelongToCountry implements ValidationRule
{
    public function __construct(private readonly ?string $countryCode) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $ids = is_array($value) ? array_values($value) : [$value];
        $ids = array_values(array_filter($ids, static fn (mixed $id): bool => $id !== null && $id !== ''));

        foreach ($ids as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                $fail('All selected address areas must be valid identifiers.');

                return;
            }
        }

        if ($ids === []) {
            return;
        }

        if ($this->countryCode === null || mb_trim($this->countryCode) === '') {
            $fail('Select a country before selecting an address area.');

            return;
        }

        $ids = array_values(array_unique($ids));
        $areaClass = config('filament-addressing.resources.areas.model', AddressArea::class);
        $count = $areaClass::query()
            ->where('country_code', mb_strtoupper(mb_trim($this->countryCode)))
            ->whereIn('id', $ids)
            ->count();

        if ($count !== count($ids)) {
            $fail('All selected address areas must belong to the selected country.');
        }
    }
}
