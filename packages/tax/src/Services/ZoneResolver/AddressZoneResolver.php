<?php

declare(strict_types=1);

namespace AIArmada\Tax\Services\ZoneResolver;

use AIArmada\Addressing\Data\ResolvedAddressGeographyData;
use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Tax\Contracts\TaxZoneResolverCacheInterface;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\ResolveTaxGeography;
use AIArmada\Tax\Queries\TaxOwnerScope;
use AIArmada\Tax\Services\TaxCalculationMemo;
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

    public function isEnabled(): bool
    {
        if ($this->enabled !== null) {
            return $this->enabled;
        }

        return (bool) config('tax.features.zone_resolution.use_customer_address', true);
    }

    public function getAddressPriority(): string
    {
        if ($this->addressPriority !== null) {
            return $this->addressPriority;
        }

        return (string) config('tax.features.zone_resolution.address_priority', 'shipping');
    }

    public function resolve(?string $zoneId, array $context): ?TaxZone
    {
        if ($this->isEnabled() === false) {
            return null;
        }

        $context['owner'] = TaxOwnerScope::resolve($context);
        $cacheKey = $this->buildCacheKey($context);

        if (array_key_exists($cacheKey, $this->resolvedZones)) {
            return $this->resolvedZones[$cacheKey];
        }

        if (count($this->resolvedZones) >= self::MAX_RESOLVED_ZONES) {
            $this->resolvedZones = [];
        }

        $memo = $context['_tax_memo'] ?? null;
        $address = app(ResolveTaxGeography::class)->execute($context, $memo instanceof TaxCalculationMemo ? $memo : null, $this->getAddressPriority());

        if ($address === null) {
            return $this->resolvedZones[$cacheKey] = null;
        }

        return $this->resolvedZones[$cacheKey] = $this->findZoneByAddress(
            $address,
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
    private function buildCacheKey(array $context): string
    {
        $owner = TaxOwnerScope::resolve($context);

        return md5(serialize([
            'address_priority' => $this->getAddressPriority(),
            'addresses' => array_intersect_key($context, array_flip(['tax_address', 'shipping_address', 'billing_address', 'address'])),
            'owner_enabled' => OwnerScopeConfigFactory::forModelClass(TaxZone::class)->enabled,
            'owner_type' => $owner?->getMorphClass(),
            'owner_id' => $owner?->getKey(),
            'include_global' => TaxOwnerScope::includesGlobal(),
        ]));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function findZoneByAddress(ResolvedAddressGeographyData $address, array $context): ?TaxZone
    {
        /** @var Builder<TaxZone> $query */
        $query = TaxOwnerScope::apply(TaxZone::forGeography($address)->where('is_additive', false), $context);

        if (($context['owner'] ?? null) !== null && TaxOwnerScope::includesGlobal()) {
            $column = OwnerScopeConfigFactory::forModelClass(TaxZone::class)->ownerIdColumn;
            $query->orderBy(new IdentifierExpression(
                'case when %s is null then 1 else 0 end',
                [$query->getModel()->qualifyColumn($column)],
            ));
        }

        return $query
            ->orderBy('id')
            ->with(['country', 'areas'])
            ->first();
    }
}
