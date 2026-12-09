<?php

declare(strict_types=1);

namespace AIArmada\Shipping\Features\Rates\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Shipping\Features\Rates\Api\RatesApi;
use AIArmada\Shipping\Features\Rates\Models\ShippingRate;
use AIArmada\Shipping\Features\Rates\Models\ShippingZone;

final readonly class EloquentRatesApi implements RatesApi
{
    public function zoneModelClass(): string
    {
        return ShippingZone::class;
    }

    public function rateModelClass(): string
    {
        return ShippingRate::class;
    }

    public function zoneOptions(): array
    {
        $query = ShippingZone::query()
            ->withoutGlobalScope(OwnerScope::class)
            ->where('active', true);

        if (OwnerScopeConfigFactory::fromConfig('shipping.owner')->enabled) {
            $owner = OwnerContext::resolve();

            if ($owner === null && ! OwnerContext::isExplicitGlobal()) {
                return [];
            }

            $query->forOwner($owner, includeGlobal: false);
        }

        return $query->orderBy('name')->pluck('name', 'id')->all();
    }

    public function formattedBaseRate(int $baseRateMinor): string
    {
        $rate = new ShippingRate;
        $rate->forceFill(['base_rate' => $baseRateMinor]);

        return $rate->formatted_base_rate;
    }

    public function deliveryEstimate(?int $estimatedDaysMin, ?int $estimatedDaysMax): ?string
    {
        $rate = new ShippingRate;
        $rate->forceFill([
            'estimated_days_min' => $estimatedDaysMin,
            'estimated_days_max' => $estimatedDaysMax,
        ]);

        return $rate->getDeliveryEstimate();
    }
}
