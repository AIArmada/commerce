<?php

declare(strict_types=1);

namespace AIArmada\Promotions\Actions;

use AIArmada\Promotions\Models\Promotion;

final readonly class DeletePromotionRows
{
    public function handle(Promotion $promotion, string $promotionId): void
    {
        $connection = $promotion->getConnection();

        $connection->table('promotions')
            ->where($promotion->getKeyName(), $promotionId)
            ->delete();

        $connection->table('promotionables')
            ->where('promotion_id', $promotionId)
            ->delete();
    }
}
