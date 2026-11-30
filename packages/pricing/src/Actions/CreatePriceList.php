<?php

declare(strict_types=1);

namespace AIArmada\Pricing\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Pricing\Models\PriceList;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class CreatePriceList
{
    /** @param array<string, mixed> $attributes */
    public function execute(array $attributes): PriceList
    {
        return DB::transaction(function () use ($attributes): PriceList {
            $record = new PriceList($attributes);

            if (OwnerScopeConfigFactory::fromConfig('pricing.owner')->enabled) {
                $owner = OwnerContext::resolve();
                OwnerContext::assertResolvedOrExplicitGlobal($owner);

                if ($owner !== null) {
                    $record->assignOwner($owner);
                }
            }

            if (! $record->save()) {
                throw new RuntimeException('Pricing record write was cancelled.');
            }

            return $record;
        });
    }
}
