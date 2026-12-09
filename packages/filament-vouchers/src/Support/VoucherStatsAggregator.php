<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Support;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use Illuminate\Database\Eloquent\Model;

final class VoucherStatsAggregator
{
    /**
     * @return array{
     *     total: int,
     *     active: int,
     *     upcoming: int,
     *     expired: int,
     *     manual_redemptions: int,
     *     total_discount_minor: int,
     * }
     */
    public function overview(): array
    {
        /** @var array{total: int, active: int, upcoming: int, expired: int, manual_redemptions: int, total_discount_minor: int} $overview */
        $overview = OwnerCache::remember(
            OwnerContext::resolve(),
            'filament-vouchers.stats-overview',
            30,
            static fn (): array => app(LifecycleApi::class)->overviewStatistics(),
        );

        return $overview;
    }

    /**
     * @return array<string, mixed>
     */
    public function statistics(Model $voucher): array
    {
        return app(LifecycleApi::class)->voucherStatistics((string) $voucher->getKey());
    }
}
