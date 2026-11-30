<?php

declare(strict_types=1);

namespace AIArmada\Tax\Services\ZoneResolver;

use AIArmada\Tax\Contracts\TaxZoneResolverCacheInterface;
use AIArmada\Tax\Exceptions\TaxZoneNotFoundException;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\ResolveTaxGeography;
use AIArmada\Tax\Services\TaxCalculationMemo;

final class CompositeZoneResolver implements TaxZoneResolverCacheInterface, TaxZoneResolverInterface
{
    /** @var array<int, TaxZoneResolverInterface> */
    private array $resolvers;

    private DefaultZoneResolver $defaultResolver;

    /** @param array<int, TaxZoneResolverInterface>|null $resolvers */
    public function __construct(
        ?array $resolvers = null,
        ?DefaultZoneResolver $defaultResolver = null,
    ) {
        $this->resolvers = $resolvers ?? [
            new ZoneIdResolver,
            new AddressZoneResolver,
        ];
        $this->defaultResolver = $defaultResolver ?? new DefaultZoneResolver;
    }

    public function resolve(?string $zoneId, array $context): ?TaxZone
    {
        foreach ($this->resolvers as $resolver) {
            $zone = $resolver->resolve($zoneId, $context);

            if ($zone !== null) {
                return $zone;
            }
        }

        if (config('tax.features.zone_resolution.use_customer_address', true)) {
            $memo = $context['_tax_memo'] ?? null;
            $address = app(ResolveTaxGeography::class)->execute($context, $memo instanceof TaxCalculationMemo ? $memo : null, $this->getAddressPriority());

            if ($address !== null) {
                throw new TaxZoneNotFoundException('No configured tax zone matches the sourcing address', country: $address->countryCode);
            }
        }

        $zone = $this->defaultResolver->resolve($zoneId, $context);

        if ($zone !== null) {
            return $zone;
        }

        return $this->defaultResolver->handleUnknown();
    }

    public function getAddressPriority(): string
    {
        foreach ($this->resolvers as $resolver) {
            if ($resolver instanceof AddressZoneResolver && $resolver->isEnabled()) {
                return $resolver->getAddressPriority();
            }
        }

        return (string) config('tax.features.zone_resolution.address_priority', 'shipping');
    }

    public function clearCache(): void
    {
        foreach ($this->resolvers as $resolver) {
            if ($resolver instanceof TaxZoneResolverCacheInterface) {
                $resolver->clearCache();
            }
        }

        $this->defaultResolver->clearCache();
    }
}
