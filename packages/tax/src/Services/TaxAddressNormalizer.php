<?php

declare(strict_types=1);

namespace AIArmada\Tax\Services;

final class TaxAddressNormalizer
{
    /**
     * @param  array<string, mixed>  $context
     * @return array{country: string, state: ?string, postcode: ?string}|null
     */
    public static function fromContext(array $context, ?string $priority = null): ?array
    {
        $priority ??= (string) config('tax.features.zone_resolution.address_priority', 'shipping');

        return self::normalize($context[$priority . '_address'] ?? null)
            ?? self::normalize($context['address'] ?? null)
            ?? self::normalize($context[$priority === 'billing' ? 'shipping_address' : 'billing_address'] ?? null);
    }

    /** @return array{country: string, state: ?string, postcode: ?string}|null */
    public static function normalize(mixed $address): ?array
    {
        if (is_object($address) && $address::class === 'AIArmada\\Addressing\\Data\\AddressData') {
            $address = get_object_vars($address);
        }

        if (! is_array($address)) {
            return null;
        }

        foreach (['country_code', 'countryCode', 'country', 'state_code', 'state', 'region', 'postcode', 'postal_code', 'zip'] as $key) {
            if (isset($address[$key]) && ! is_string($address[$key])) {
                return null;
            }
        }

        $country = self::firstString($address, ['country_code', 'countryCode', 'country']);
        $state = self::firstString($address, ['state_code', 'state', 'region']);
        $postcode = self::firstString($address, ['postcode', 'postal_code', 'zip']);

        if ($country === null || preg_match('/^[A-Z]{2}$/D', mb_strtoupper($country)) !== 1) {
            return null;
        }

        return [
            'country' => mb_strtoupper($country),
            'state' => $state === null ? null : mb_strtoupper($state),
            'postcode' => $postcode,
        ];
    }

    /**
     * @param  array<string, mixed>  $address
     * @param  list<string>  $keys
     */
    private static function firstString(array $address, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $address[$key] ?? null;

            if (is_string($value) && mb_trim($value) !== '') {
                return mb_trim($value);
            }
        }

        return null;
    }
}
