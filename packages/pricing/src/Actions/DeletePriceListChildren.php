<?php

declare(strict_types=1);

namespace AIArmada\Pricing\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Pricing\Models\PriceList;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class DeletePriceListChildren
{
    public function execute(PriceList $list): void
    {
        if (OwnerScopeConfigFactory::fromConfig('pricing.owner')->enabled) {
            $owner = OwnerContext::resolve();
            OwnerContext::assertResolvedOrExplicitGlobal($owner);

            if (($owner === null && ! $list->isGlobal()) || ($owner !== null && ! $list->belongsToOwner($owner))) {
                throw new AuthorizationException('Cannot delete prices outside the current owner scope.');
            }
        }

        $list->prices()->delete();
        $list->tiers()->delete();
    }
}
