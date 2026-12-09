<?php

declare(strict_types=1);

namespace AIArmada\Cart\Data;

final readonly class CartStatsData
{
    /**
     * @param  list<array{currency: ?string, total: int}>  $totalsByCurrency
     * @param  list<int>  $activeChart
     */
    public function __construct(
        public int $activeCarts,
        public int $cartsWithItems,
        public int $checkoutsInProgress,
        public int $recentAbandonments,
        public int $highValueCarts,
        public int $checkoutsStarted24h,
        public int $abandoned24h,
        public array $totalsByCurrency,
        public array $activeChart,
    ) {}
}
