<?php

declare(strict_types=1);

namespace AIArmada\Tax\Queries;

use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Services\TaxAddressNormalizer;
use AIArmada\Tax\Services\TaxCalculationMemo;
use Closure;
use InvalidArgumentException;

final class ResolveAdditiveTaxZones
{
    /**
     * @param  array<string, mixed>  $context
     * @return list<TaxZone>
     */
    public function execute(?TaxZone $base, ?string $explicitZoneId, array $context, ?TaxCalculationMemo $memo = null): array
    {
        // A deliberately selected zone is a complete explicit calculation scope.
        if ($explicitZoneId !== null || ! config('tax.features.zone_resolution.use_customer_address', true)) {
            return [];
        }

        $address = TaxAddressNormalizer::fromContext($context);

        if ($address === null) {
            return [];
        }

        ['country' => $country, 'state' => $state, 'postcode' => $postcode] = $address;
        $owner = TaxOwnerScope::resolve($context);

        $key = serialize([$address, config('tax.features.owner.enabled', false), $owner?->getMorphClass(), $owner?->getKey(), TaxOwnerScope::includesGlobal()]);

        /** @var Closure(): list<TaxZone> $load */
        $load = static function () use ($country, $state, $postcode, $context, $owner): array {
            $query = TaxOwnerScope::apply(TaxZone::forAddress($country, $state, $postcode), $context)
                ->where('is_additive', true)
                ->reorder();

            if ($owner !== null && TaxOwnerScope::includesGlobal()) {
                $query->orderByRaw('case when owner_id is null then 1 else 0 end');
            }

            $zones = [];
            $seen = [];

            foreach ($query->orderByDesc('priority')->orderBy('id')->cursor() as $zone) {
                if (! $zone->matchesAddress($country, $state, $postcode)) {
                    continue;
                }

                if (count($zone->countries ?? []) !== 1) {
                    throw new InvalidArgumentException('An additive jurisdiction must belong to exactly one country.');
                }

                // An owned version of a jurisdiction shadows its global counterpart.
                if (isset($seen[$zone->code])) {
                    if ($seen[$zone->code]->owner_id === $zone->owner_id && $seen[$zone->code]->owner_type === $zone->owner_type) {
                        throw new InvalidArgumentException('Duplicate additive jurisdiction code.');
                    }

                    if (! config('tax.features.owner.enabled', false)) {
                        throw new InvalidArgumentException('Ambiguous additive jurisdiction in unscoped mode.');
                    }

                    continue;
                }

                $seen[$zone->code] = $zone;
                $zones[] = $zone;
            }

            return $zones;
        };

        $zones = $memo === null ? $load() : $memo->jurisdictions($key, $load);

        if ($zones !== [] && ($base === null || ! $base->matchesAddress($country, $state, $postcode))) {
            throw new InvalidArgumentException('Additive jurisdictions require a matching base tax zone.');
        }

        return $zones;
    }
}
