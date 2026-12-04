<?php

declare(strict_types=1);

namespace AIArmada\Tax\Services\ZoneResolver;

use AIArmada\CommerceSupport\Support\IdentifierExpression;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Tax\Contracts\TaxZoneResolverCacheInterface;
use AIArmada\Tax\Exceptions\TaxZoneNotFoundException;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\TaxOwnerScope;
use Illuminate\Support\Str;

final class DefaultZoneResolver implements TaxZoneResolverCacheInterface, TaxZoneResolverInterface
{
    private const int MAX_RESOLVED_ZONES = 500;

    /**
     * @var array<string, TaxZone|null>
     */
    private array $resolvedZones = [];

    private ?string $fallbackZoneId;

    private string $unknownBehavior;

    public function __construct(?string $fallbackZoneId = null, ?string $unknownBehavior = null)
    {
        $this->fallbackZoneId = $fallbackZoneId;
        $this->unknownBehavior = $unknownBehavior ?? '';
    }

    private function getFallbackZoneId(): ?string
    {
        if ($this->fallbackZoneId !== null) {
            return $this->fallbackZoneId;
        }

        return config('tax.features.zone_resolution.fallback_zone_id');
    }

    private function getUnknownBehavior(): string
    {
        if ($this->unknownBehavior !== '') {
            return $this->unknownBehavior;
        }

        return (string) config('tax.features.zone_resolution.unknown_zone_behavior', 'default');
    }

    public function resolve(?string $zoneId, array $context): ?TaxZone
    {
        $context['owner'] = TaxOwnerScope::resolve($context);
        $cacheKey = $this->buildCacheKey($context);

        if (array_key_exists($cacheKey, $this->resolvedZones)) {
            return $this->resolvedZones[$cacheKey];
        }

        if (count($this->resolvedZones) >= self::MAX_RESOLVED_ZONES) {
            $this->resolvedZones = [];
        }

        $query = TaxOwnerScope::apply(TaxZone::query(), $context)
            ->default()
            ->where('is_additive', false)
            ->active()
            ->orderByDesc('priority');

        if (($context['owner'] ?? null) !== null && TaxOwnerScope::includesGlobal()) {
            $column = OwnerScopeConfigFactory::forModelClass(TaxZone::class)->ownerIdColumn;
            $query->orderBy(new IdentifierExpression(
                'case when %s is null then 1 else 0 end',
                [$query->getModel()->qualifyColumn($column)],
            ));
        }

        $defaultZone = $query->orderBy('id')->first();

        if ($defaultZone !== null) {
            return $this->resolvedZones[$cacheKey] = $defaultZone;
        }

        $fallbackZoneId = $this->getFallbackZoneId();

        if ($fallbackZoneId !== null && Str::isUuid($fallbackZoneId)) {
            $fallbackZone = TaxOwnerScope::apply(TaxZone::query(), $context)
                ->whereKey($fallbackZoneId)
                ->where('is_additive', false)
                ->active()
                ->first();

            if ($fallbackZone !== null) {
                return $this->resolvedZones[$cacheKey] = $fallbackZone;
            }
        }

        return $this->resolvedZones[$cacheKey] = null;
    }

    public function clearCache(): void
    {
        $this->resolvedZones = [];
    }

    public function handleUnknown(): null
    {
        return match ($this->getUnknownBehavior()) {
            'error' => throw new TaxZoneNotFoundException('No tax zone could be resolved'),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function buildCacheKey(array $context): string
    {
        $owner = TaxOwnerScope::resolve($context);

        return md5(serialize([
            'fallback_zone_id' => $this->getFallbackZoneId(),
            'owner_enabled' => OwnerScopeConfigFactory::forModelClass(TaxZone::class)->enabled,
            'owner_type' => $owner?->getMorphClass(),
            'owner_id' => $owner?->getKey(),
            'include_global' => TaxOwnerScope::includesGlobal(),
        ]));
    }
}
