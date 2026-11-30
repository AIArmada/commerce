<?php

declare(strict_types=1);

namespace AIArmada\Tax\Services;

use InvalidArgumentException;

final class TaxAddressNormalizer
{
    /**
     * @param  array<string, mixed>  $context
     * @return array{country: string, state: ?string, postcode: ?string}|null
     */
    public static function fromContext(array $context, ?string $priority = null): ?array
    {
        if (array_key_exists('tax_address', $context)) {
            return self::normalize($context['tax_address'])
                ?? throw new InvalidArgumentException('An explicit tax sourcing address must contain a valid country.');
        }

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

        $country = self::firstString($address, ['country_code', 'countryCode', 'country']);
        $state = self::firstString($address, ['state_code', 'state', 'region']);
        $postcode = self::firstString($address, ['postcode', 'postal_code', 'zip'], allowInteger: true);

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
    private static function firstString(array $address, array $keys, bool $allowInteger = false): ?string
    {
        foreach ($keys as $key) {
            $value = $address[$key] ?? null;

            if ($allowInteger && is_int($value) && $value >= 0) {
                return (string) $value;
            }

            if (is_string($value) && mb_trim($value) !== '') {
                return mb_trim($value);
            }
        }

        return null;
    }
}
