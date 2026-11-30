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

        $raw = array_key_exists('tax_address', $context)
            ? $context['tax_address']
            : ($context[$priority . '_address'] ?? $context['address'] ?? $context[$priority === 'billing' ? 'shipping_address' : 'billing_address'] ?? null);

        if ($raw === null || $raw === []) {
            if (array_key_exists('tax_address', $context)) {
                throw new InvalidArgumentException('An explicit tax sourcing address is required.');
            }

            return null;
        }

        $address = $raw instanceof AddressData ? $raw : (is_array($raw) ? AddressData::from($raw) : null);

        if ($address === null) {
            throw new InvalidArgumentException('Tax sourcing requires AddressData or its canonical array representation.');
        }

        $assignments = is_array($raw) ? ($raw['area_assignments'] ?? []) : [];

        if (! is_array($assignments)) {
            throw new InvalidArgumentException('Address area assignments must be a role-to-ID map.');
        }

        $resolve = fn (): ResolvedAddressGeographyData => $this->geography->resolve($address, $assignments);

        return $memo === null ? $resolve() : $memo->geography(serialize([$address, $assignments]), $resolve);
    }
}
