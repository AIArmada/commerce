<?php

declare(strict_types=1);

namespace AIArmada\Pricing\Actions;

use AIArmada\Pricing\Models\PriceList;
use RuntimeException;

final readonly class DeletePriceList
{
    public function execute(PriceList $list): bool
    {
        return $list->getConnection()->transaction(function () use ($list): bool {
            $locked = PriceList::query()->forOwner()->whereKey($list->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->delete()) {
                throw new RuntimeException('Pricing record deletion was cancelled.');
            }

            return true;
        });
    }
}
