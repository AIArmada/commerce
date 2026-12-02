<?php

declare(strict_types=1);

namespace AIArmada\Promotions\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Promotions\Models\Promotion;
use Illuminate\Database\Eloquent\Builder;

final readonly class IncrementPromotionUsage
{
    public function handle(Promotion $promotion): bool
    {
        $query = Promotion::query()->whereKey($promotion->getKey())
            ->where(function (Builder $builder): void {
                $builder->whereNull('usage_limit')
                    ->orWhereColumn('usage_count', '<', 'usage_limit');
            });

        $config = OwnerScopeConfigFactory::forModelClass(Promotion::class);

        if ($config->enabled) {
            $owned = OwnerWriteGuard::findOrFailForOwner(Promotion::class, $promotion->getKey());
            $query->where($config->ownerTypeColumn, $owned->getAttribute($config->ownerTypeColumn))
                ->where($config->ownerIdColumn, $owned->getAttribute($config->ownerIdColumn));
        }

        if ($query->increment('usage_count') !== 1) {
            return false;
        }

        $promotion->refresh();

        return true;
    }
}
