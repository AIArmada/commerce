<?php

declare(strict_types=1);

namespace AIArmada\Tax\Queries;

use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Data\ResolvedAddressGeographyData;
use AIArmada\Addressing\Features\Geography\Api\AddressGeographyResolver;
use AIArmada\Tax\Services\TaxCalculationMemo;
use InvalidArgumentException;

final readonly class ResolveTaxGeography
{
    public function __construct(private AddressGeographyResolver $geography) {}

    /**
     * @param array<string, mixed> $context
     */
    public function execute(array $context, ?TaxCalculationMemo $memo = null, ?string $priority = null): ?ResolvedAddressGeographyData
    {
        $priority ??= (string) config('tax.features.zone_resolution.address_priority', 'shipping');

        $explicit = array_key_exists('tax_address', $context);
        $candidates = $explicit
            ? [$context['tax_address']]
            : [$context[$priority . '_address'] ?? null, $context['address'] ?? null, $context[$priority === 'billing' ? 'shipping_address' : 'billing_address'] ?? null];

        foreach ($candidates as $raw) {
            $address = $raw instanceof AddressData ? $raw : (is_array($raw) ? AddressData::from($raw) : null);

            if ($address === null || ($address->countryId === null && $address->countryCode === null && $address->country === null)) {
                continue;
            }

            $assignments = is_array($raw) ? ($raw['area_assignments'] ?? []) : [];

            if (! is_array($assignments)) {
                throw new InvalidArgumentException('Address area assignments must be a role-to-ID map.');
            }

            $resolve = fn (): ResolvedAddressGeographyData => $this->geography->resolve($address, $assignments);

            return $memo === null ? $resolve() : $memo->geography(serialize([$address, $assignments]), $resolve);
        }

        if ($explicit) {
            throw new InvalidArgumentException('An explicit tax sourcing address is required.');
        }

        return null;
    }
}
