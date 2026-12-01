<?php

declare(strict_types=1);

namespace AIArmada\Tax\Queries;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Services\TaxCalculationMemo;
use Closure;
use InvalidArgumentException;

final class ResolveAdditiveTaxZones
{
    /**
     * @param  array<string, mixed>  $context
     * @return list<TaxZone>
     */
    public function execute(?TaxZone $base, ?string $explicitZoneId, array $context, ?TaxCalculationMemo $memo = null, ?string $priority = null): array
    {
        // A deliberately selected zone is a complete explicit calculation scope.
        if ($explicitZoneId !== null || ! config('tax.features.zone_resolution.use_customer_address', true)) {
            return [];
        }

        $address = app(ResolveTaxGeography::class)->execute($context, $memo, $priority);

        if ($address === null) {
            return [];
        }

        $owner = TaxOwnerScope::resolve($context);

        $key = serialize([$address, $base?->id, OwnerScopeConfigFactory::fromConfig('tax.owner')->enabled, $owner?->getMorphClass(), $owner?->getKey(), TaxOwnerScope::includesGlobal()]);

        /** @var Closure(): list<TaxZone> $load */
        $load = static function () use ($address, $context, $owner, $base): array {
            $query = TaxOwnerScope::apply(TaxZone::forGeography($address), $context)
                ->where('is_additive', true)
                ->reorder();

            if ($owner !== null && TaxOwnerScope::includesGlobal()) {
                $query->orderByRaw('case when owner_id is null then 1 else 0 end');
            }

            $zones = [];
            $seen = [];

            foreach ($query->orderByDesc('priority')->orderBy('id')->with(['country', 'areas'])->get() as $zone) {
                if ($zone->country_id !== $address->countryId) {
                    throw new InvalidArgumentException('An additive jurisdiction must belong to exactly one country.');
                }

                // An owned version of a jurisdiction shadows its global counterpart.
                if (isset($seen[$zone->code])) {
                    if ($seen[$zone->code]->owner_id === $zone->owner_id && $seen[$zone->code]->owner_type === $zone->owner_type) {
                        throw new InvalidArgumentException('Duplicate additive jurisdiction code.');
                    }

                    if (! OwnerScopeConfigFactory::fromConfig('tax.owner')->enabled) {
                        throw new InvalidArgumentException('Ambiguous additive jurisdiction in unscoped mode.');
                    }

                    continue;
                }

                $seen[$zone->code] = $zone;
                $zones[] = $zone;
            }

            if ($zones !== [] && ($base === null || ! TaxOwnerScope::apply(TaxZone::forGeography($address), $context)->whereKey($base->id)->exists())) {
                throw new InvalidArgumentException('Additive jurisdictions require a matching base tax zone.');
            }

            return $zones;
        };

        $zones = $memo === null ? $load() : $memo->jurisdictions($key, $load);

        return $zones;
    }
}
