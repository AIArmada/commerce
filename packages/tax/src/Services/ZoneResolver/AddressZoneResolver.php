<?php

declare(strict_types=1);

namespace AIArmada\Tax\Services\ZoneResolver;

use AIArmada\Tax\Contracts\TaxZoneResolverCacheInterface;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\TaxOwnerScope;
use AIArmada\Tax\Services\TaxAddressNormalizer;
use Illuminate\Database\Eloquent\Builder;

final class AddressZoneResolver implements TaxZoneResolverCacheInterface, TaxZoneResolverInterface
{
    private const int MAX_RESOLVED_ZONES = 500;

    /**
     * @var array<string, TaxZone|null>
     */
    private array $resolvedZones = [];

    private ?bool $enabled;

    private ?string $addressPriority;

    public function __construct(?bool $enabled = null, ?string $addressPriority = null)
    {
        $this->enabled = $enabled;
        $this->addressPriority = $addressPriority;
    }

    private function isEnabled(): bool
    {
        if ($this->enabled !== null) {
            return $this->enabled;
        }

        return (bool) config('tax.features.zone_resolution.use_customer_address', true);
    }

    private function getAddressPriority(): string
    {
        if ($this->addressPriority !== null) {
            return $this->addressPriority;
        }

        return (string) config('tax.features.zone_resolution.address_priority', 'shipping');
    }

    public function resolve(?string $zoneId, array $context): ?TaxZone
    {
        if (! $this->isEnabled()) {
            return null;
        }

        $address = TaxAddressNormalizer::fromContext($context, $this->getAddressPriority());

        if ($address === null) {
            return null;
        }

        ['country' => $country, 'state' => $state, 'postcode' => $postcode] = $address;
        $context['owner'] = TaxOwnerScope::resolve($context);
        $cacheKey = $this->buildCacheKey($country, $state, $postcode, $context);

        if (array_key_exists($cacheKey, $this->resolvedZones)) {
            return $this->resolvedZones[$cacheKey];
        }

        if (count($this->resolvedZones) >= self::MAX_RESOLVED_ZONES) {
            $this->resolvedZones = [];
        }

        return $this->resolvedZones[$cacheKey] = $this->findZoneByAddress(
            $country,
            $state,
            $postcode,
            $context,
        );
    }

    public function clearCache(): void
    {
        $this->resolvedZones = [];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function buildCacheKey(string $country, ?string $state, ?string $postcode, array $context): string
    {
        $owner = TaxOwnerScope::resolve($context);

        return md5(serialize([
            'country' => $country,
            'state' => $state,
            'postcode' => $postcode,
            'owner_enabled' => (bool) config('tax.features.owner.enabled', false),
            'owner_type' => $owner?->getMorphClass(),
            'owner_id' => $owner?->getKey(),
            'include_global' => TaxOwnerScope::includesGlobal(),
        ]));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function findZoneByAddress(string $country, ?string $state, ?string $postcode, array $context): ?TaxZone
    {
        /** @var Builder<TaxZone> $query */
        $query = TaxOwnerScope::apply(TaxZone::forAddress($country, $state, $postcode)->where('is_additive', false), $context);

        if (($context['owner'] ?? null) !== null && TaxOwnerScope::includesGlobal()) {
            $query->orderByRaw('case when owner_id is null then 1 else 0 end');
        }

        return $query
            ->orderBy('id')
            ->cursor()
            ->first(fn (TaxZone $zone) => $zone->matchesAddress($country, $state, $postcode));
    }
}
