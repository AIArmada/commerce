<?php

declare(strict_types=1);

namespace AIArmada\Promotions\Persistence;

use AIArmada\Promotions\Models\Promotion;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/** @extends Builder<Promotion> */
final class PromotionBuilder extends Builder
{
    public function delete(): never
    {
        throw new LogicException('Delete promotions through DeletePromotion or model deletion.');
    }

    public function forceDelete(): never
    {
        throw new LogicException('Delete promotions through DeletePromotion or model deletion.');
    }

    public function truncate(): never
    {
        throw new LogicException('Promotion truncation bypasses target cleanup.');
    }
}
