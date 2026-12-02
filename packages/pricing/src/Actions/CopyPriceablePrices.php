<?php

declare(strict_types=1);

namespace AIArmada\Pricing\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Pricing\Models\Price;
use AIArmada\Pricing\Models\PriceTier;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final readonly class CopyPriceablePrices
{
    public function execute(Model $source, Model $target): void
    {
        if (! $source->exists || ! $target->exists || $source->getMorphClass() !== $target->getMorphClass() || $source->is($target)) {
            throw new InvalidArgumentException('Price copying requires distinct persisted records of the same type.');
        }

        $connection = (new Price)->getConnection();

        if ($source->getConnection() !== $connection || $target->getConnection() !== $connection || (new PriceTier)->getConnection() !== $connection) {
            throw new InvalidArgumentException('Price copying requires a shared database connection.');
        }

        $connection->transaction(function () use ($source, $target): void {
            $records = $source->newQuery()->whereKey([$source->getKey(), $target->getKey()])
                ->orderBy($source->getKeyName())->sharedLock()->get();

            if ($records->count() !== 2) {
                throw new InvalidArgumentException('Price copying requires two accessible persisted records.');
            }

            $query = Price::query();
            $tiers = PriceTier::query();

            if (OwnerScopeConfigFactory::forModelClass(Price::class)->enabled) {
                $query->forOwner(OwnerContext::CURRENT, false);
            }

            if (OwnerScopeConfigFactory::forModelClass(PriceTier::class)->enabled) {
                $tiers->forOwner(OwnerContext::CURRENT, false);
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
