<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Stock\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class DeleteInventoryLevel
{
    public function execute(InventoryLevel $level): bool
    {
        return DB::transaction(function () use ($level): bool {
            $query = $this->ownedQuery();

            $locked = $query->whereKey($level->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->delete()) {
                throw new RuntimeException('Inventory level deletion was cancelled.');
            }

            return true;
        }, 3);
    }

    /** @return Builder<InventoryLevel> */
    private function ownedQuery(): Builder
    {
        $query = InventoryLevel::query();

        if (InventoryOwnerScope::isEnabled()) {
            $owner = InventoryOwnerScope::resolveOwner();
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
            $query->forOwner($owner, false);
        }

        return $query;
    }
}
