<?php

declare(strict_types=1);

namespace AIArmada\Pricing\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Pricing\Models\Price;
use AIArmada\Pricing\Models\PriceTier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final readonly class CopyPriceablePrices
{
    public function execute(Model $source, Model $target): void
    {
        if (! $source->exists || ! $target->exists || $source->getMorphClass() !== $target->getMorphClass() || $source->is($target)) {
            throw new InvalidArgumentException('Price copying requires distinct persisted records of the same type.');
        }

        DB::transaction(function () use ($source, $target): void {
            $query = Price::query();
            $tiers = PriceTier::query();

            if (OwnerScopeConfigFactory::fromConfig('pricing.owner')->enabled) {
                $owner = OwnerContext::resolve();
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
                $query->forOwner($owner, false);
                $tiers->forOwner($owner, false);
            }

            $query->where('priceable_type', $source->getMorphClass())
                ->where('priceable_id', $source->getKey())
                ->orderBy('id')
                ->chunkById(100, function ($prices) use ($target): void {
                    foreach ($prices as $price) {
                        $copy = $price->replicate();
                        $copy->priceable_id = $target->getKey();
                        if (! $copy->save()) {
                            throw new RuntimeException('Pricing record write was cancelled.');
                        }
                    }
                });

            $tiers->where('tierable_type', $source->getMorphClass())
                ->where('tierable_id', $source->getKey())
                ->orderBy('id')
                ->chunkById(100, function ($records) use ($target): void {
                    foreach ($records as $tier) {
                        $copy = $tier->replicate();
                        $copy->tierable_id = $target->getKey();
                        if (! $copy->save()) {
                            throw new RuntimeException('Pricing record write was cancelled.');
                        }
                    }
                });
        }, 3);
    }
}
