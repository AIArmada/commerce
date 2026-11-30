<?php

declare(strict_types=1);

namespace AIArmada\Promotions\Support;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Models\Order;
use AIArmada\Promotions\Models\Promotion;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use AIArmada\Vouchers\Features\Lifecycle\States\Active;
use AIArmada\Vouchers\Features\Lifecycle\States\VoucherStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Collection;
use Throwable;

final class PromotionPerformanceInsights
{
    /**
     * @return array{
     *     total_promotions: int,
     *     active_promotions: int,
     *     code_promotions: int,
     *     automatic_promotions: int,
     *     total_redemptions: int,
     *     code_redemptions: int,
     *     automatic_redemptions: int,
     *     active_redemptions: int,
     *     issued_vouchers: int,
     *     redeemed_promotion_vouchers: int,
     *     active_promotion_vouchers: int,
     *     total_orders: int,
     *     influenced_orders: int,
     *     code_influenced_orders: int,
     *     automatic_influenced_orders: int,
     *     influenced_revenue_minor: int,
     *     attributed_discount_minor: int,
     *     reporting_currency: string|null,
     *     currency_count: int,
     *     influenced_order_rate: float,
     * }
     */
    public function overview(): array
    {
        $baseQuery = $this->promotions();
        $now = CarbonImmutable::now();

        /** @var object{total_promotions: int|string, active_promotions: int|string, code_promotions: int|string, automatic_promotions: int|string, total_redemptions: int|string, code_redemptions: int|string, automatic_redemptions: int|string, active_redemptions: int|string} $counts */
        $counts = (clone $baseQuery)
            ->selectRaw(
                'COUNT(*) as total_promotions, ' .
                'SUM(CASE WHEN is_active = ? AND (ends_at IS NULL OR ends_at >= ?) THEN 1 ELSE 0 END) as active_promotions, ' .
                'SUM(CASE WHEN code IS NOT NULL THEN 1 ELSE 0 END) as code_promotions, ' .
                'SUM(CASE WHEN code IS NULL THEN 1 ELSE 0 END) as automatic_promotions, ' .
                'COALESCE(SUM(usage_count), 0) as total_redemptions, ' .
                'COALESCE(SUM(CASE WHEN code IS NOT NULL THEN usage_count ELSE 0 END), 0) as code_redemptions, ' .
                'COALESCE(SUM(CASE WHEN code IS NULL THEN usage_count ELSE 0 END), 0) as automatic_redemptions, ' .
                'COALESCE(SUM(CASE WHEN is_active = ? AND (ends_at IS NULL OR ends_at >= ?) THEN usage_count ELSE 0 END), 0) as active_redemptions',
                [true, $now, true, $now],
            )
            ->first();

        return array_merge([
            'total_promotions' => (int) $counts->total_promotions,
            'active_promotions' => (int) $counts->active_promotions,
            'code_promotions' => (int) $counts->code_promotions,
            'automatic_promotions' => (int) $counts->automatic_promotions,
            'total_redemptions' => (int) $counts->total_redemptions,
            'code_redemptions' => (int) $counts->code_redemptions,
            'automatic_redemptions' => (int) $counts->automatic_redemptions,
            'active_redemptions' => (int) $counts->active_redemptions,
        ], $this->issuedVoucherOverview(clone $baseQuery), $this->orderOverview());
    }

    /**
     * @return Collection<int, array{label: string, usage_count: int}>
     */
    public function topPromotionsByUsage(int $limit = 5): Collection
    {
        return $this->promotions()
            ->where('usage_count', '>', 0)
            ->orderByDesc('usage_count')
            ->orderByDesc('updated_at')
            ->limit($limit)
            ->get(['name', 'code', 'usage_count'])
            ->map(function (Promotion $promotion): array {
                return [
                    'label' => $this->labelFor($promotion),
                    'usage_count' => (int) $promotion->usage_count,
                ];
            })
            ->values();
    }

    /**
     * @return Collection<int, array{label: string, order_count: int, influenced_revenue_minor: int, attributed_discount_minor: int}>
     */
    public function topPromotionsByOrders(int $limit = 5): Collection
    {
        return $this->loadOrderPerformance()['top']
            ->take($limit)
            ->values();
    }

    /**
     * @return Builder<Promotion>
     */
    private function promotions(): Builder
    {
        /** @var Builder<Promotion> $query */
        $query = Promotion::query()->forOwner();

        return $query;
    }

    /**
     * @param  Builder<Promotion>  $query
     * @return array{issued_vouchers: int, redeemed_promotion_vouchers: int, active_promotion_vouchers: int}
     */
    private function issuedVoucherOverview(Builder $query): array
    {
        if (! Promotion::supportsIssuedVoucherTracking()) {
            return $this->emptyIssuedVoucherOverview();
        }

        $voucherModelClass = $this->issuedVoucherModelClass();

        if ($voucherModelClass === null) {
            return $this->emptyIssuedVoucherOverview();
        }

        /** @var Model $voucherModel */
        $voucherModel = new $voucherModelClass;
        $voucherTable = $voucherModel->getTable();
        $usageTable = (new VoucherUsage)->getTable();
        $grammar = $voucherModel->getConnection()->getQueryGrammar();
        $wrappedUsageTable = $grammar->wrapTable($usageTable);
        $wrappedVoucherId = $grammar->wrap($voucherTable . '.id');
        $wrappedUsageVoucherId = $grammar->wrap($usageTable . '.voucher_id');
        $wrappedVoucherStatus = $grammar->wrap($voucherTable . '.status');

        /** @var object{issued_vouchers: int|string, redeemed_promotion_vouchers: int|string, active_promotion_vouchers: int|string} $counts */
        $counts = $voucherModel->newQuery()
            ->whereIn('promotion_id', (clone $query)->select('id'))
            ->addSelect(new Expression(
                'COUNT(*) as issued_vouchers, ' .
                "COALESCE(SUM(CASE WHEN EXISTS (SELECT 1 FROM {$wrappedUsageTable} WHERE {$wrappedUsageVoucherId} = {$wrappedVoucherId}) THEN 1 ELSE 0 END), 0) as redeemed_promotion_vouchers, " .
                "COALESCE(SUM(CASE WHEN {$wrappedVoucherStatus} = ? THEN 1 ELSE 0 END), 0) as active_promotion_vouchers",
            ))
            ->addBinding([VoucherStatus::normalize(Active::class)], 'select')
            ->first();

        return [
            'issued_vouchers' => (int) $counts->issued_vouchers,
            'redeemed_promotion_vouchers' => (int) $counts->redeemed_promotion_vouchers,
            'active_promotion_vouchers' => (int) $counts->active_promotion_vouchers,
        ];
    }

    /**
     * @return array{
     *     total_orders: int,
     *     influenced_orders: int,
     *     code_influenced_orders: int,
     *     automatic_influenced_orders: int,
     *     influenced_revenue_minor: int,
     *     attributed_discount_minor: int,
     *     reporting_currency: string|null,
     *     currency_count: int,
     *     influenced_order_rate: float,
     * }
     */
    private function orderOverview(): array
    {
        return $this->loadOrderPerformance()['overview'];
    }

    /**
     * @return array{
     *     overview: array{total_orders: int, influenced_orders: int, code_influenced_orders: int, automatic_influenced_orders: int, influenced_revenue_minor: int, attributed_discount_minor: int, reporting_currency: string|null, currency_count: int, influenced_order_rate: float},
     *     top: Collection<int, array{label: string, order_count: int, influenced_revenue_minor: int, attributed_discount_minor: int}>
     * }
     */
    private function loadOrderPerformance(): array
    {
        $owner = $this->resolveOrderOwner();

        if (config('orders.owner.enabled', false)) {
            OwnerContext::assertResolvedOrExplicitGlobal(
                $owner,
                'Promotion order insights require an owner context or explicit global context.',
            );
        }

        return OwnerCache::remember(
            $owner,
            'promotions.order-performance',
            60,
            fn (): array => $this->buildOrderPerformance(),
        );
    }

    private function resolveOrderOwner(): ?Model
    {
        if (! config('orders.owner.enabled', false)) {
            return null;
        }

        return OwnerContext::resolveConfigured(Order::ownerScopeConfig());
    }

    /**
     * @return array{
     *     overview: array{total_orders: int, influenced_orders: int, code_influenced_orders: int, automatic_influenced_orders: int, influenced_revenue_minor: int, attributed_discount_minor: int, reporting_currency: string|null, currency_count: int, influenced_order_rate: float},
     *     top: Collection<int, array{label: string, order_count: int, influenced_revenue_minor: int, attributed_discount_minor: int}>
     * }
     */
    private function buildOrderPerformance(): array
    {
        if (! $this->ordersAvailable()) {
            return ['overview' => $this->emptyOrderOverview(), 'top' => collect()];
        }

        $totalOrders = (int) Order::query()->forOwner()->count();
        $orders = Order::query()->forOwner()
            ->select(['id', 'grand_total', 'currency', 'metadata'])
            ->whereJsonLength('metadata->discount_data->allocations', '>', 0)
            ->toBase()
            ->lazyById(500);

        $influencedOrders = 0;
        $codeInfluencedOrders = 0;
        $automaticInfluencedOrders = 0;
        $influencedRevenueMinor = 0;
        $attributedDiscountMinor = 0;
        $currencies = [];
        /** @var array<string, array{label: string, order_count: int, influenced_revenue_minor: int, attributed_discount_minor: int}> $promotionPerformance */
        $promotionPerformance = [];

        foreach ($orders as $order) {
            $metadata = $order->metadata;

            if (is_string($metadata)) {
                $decoded = json_decode($metadata, true);
                $metadata = is_array($decoded) ? $decoded : null;
            }

            $appliedPromotions = $this->promotionAllocations($metadata);

            if ($appliedPromotions === []) {
                continue;
            }

            $influencedOrders++;
            $orderRevenueMinor = max(0, (int) $order->grand_total);
            $influencedRevenueMinor += $orderRevenueMinor;

            $currency = $this->normalizeString($order->currency);

            if ($currency !== null) {
                $currencies[mb_strtoupper($currency)] = true;
            }

            $hasCodePromotion = false;
            $hasAutomaticPromotion = false;
            $countedPromotionsForOrder = [];

            foreach ($appliedPromotions as $promotionPayload) {
                $label = $this->labelFromPromotionPayload($promotionPayload);
                $promotionKey = $promotionPayload['promotion_id'];
                $promotionCode = $promotionPayload['code'];
                $discountMinor = $promotionPayload['discount'];

                $attributedDiscountMinor += $discountMinor;

                if ($promotionCode !== null) {
                    $hasCodePromotion = true;
                } else {
                    $hasAutomaticPromotion = true;
                }

                if (! array_key_exists($promotionKey, $promotionPerformance)) {
                    $promotionPerformance[$promotionKey] = [
                        'label' => $label,
                        'order_count' => 0,
                        'influenced_revenue_minor' => 0,
                        'attributed_discount_minor' => 0,
                    ];
                }

                $promotionPerformance[$promotionKey]['attributed_discount_minor'] += $discountMinor;

                if (! isset($countedPromotionsForOrder[$promotionKey])) {
                    $countedPromotionsForOrder[$promotionKey] = true;
                    $promotionPerformance[$promotionKey]['order_count']++;
                    $promotionPerformance[$promotionKey]['influenced_revenue_minor'] += $orderRevenueMinor;
                }
            }

            if ($hasCodePromotion) {
                $codeInfluencedOrders++;
            }

            if ($hasAutomaticPromotion) {
                $automaticInfluencedOrders++;
            }
        }

        $currencyCount = count($currencies);
        $reportingCurrency = $currencyCount === 1 ? array_key_first($currencies) : null;

        $overview = [
            'total_orders' => $totalOrders,
            'influenced_orders' => $influencedOrders,
            'code_influenced_orders' => $codeInfluencedOrders,
            'automatic_influenced_orders' => $automaticInfluencedOrders,
            'influenced_revenue_minor' => $influencedRevenueMinor,
            'attributed_discount_minor' => $attributedDiscountMinor,
            'reporting_currency' => $reportingCurrency,
            'currency_count' => $currencyCount,
            'influenced_order_rate' => $totalOrders > 0
                ? round(($influencedOrders / $totalOrders) * 100, 1)
                : 0.0,
        ];

        $top = collect(array_values($promotionPerformance))
            ->sort(function (array $left, array $right): int {
                return $right['order_count'] <=> $left['order_count']
                    ?: $right['attributed_discount_minor'] <=> $left['attributed_discount_minor']
                    ?: strcmp($left['label'], $right['label']);
            })
            ->map(static fn (array $promotion): array => [
                'label' => (string) $promotion['label'],
                'order_count' => (int) $promotion['order_count'],
                'influenced_revenue_minor' => (int) $promotion['influenced_revenue_minor'],
                'attributed_discount_minor' => (int) $promotion['attributed_discount_minor'],
            ])
            ->values();

        return ['overview' => $overview, 'top' => $top];
    }

    /**
     * @return array{
     *     total_orders: int,
     *     influenced_orders: int,
     *     code_influenced_orders: int,
     *     automatic_influenced_orders: int,
     *     influenced_revenue_minor: int,
     *     attributed_discount_minor: int,
     *     reporting_currency: string|null,
     *     currency_count: int,
     *     influenced_order_rate: float,
     * }
     */
    private function emptyOrderOverview(): array
    {
        return [
            'total_orders' => 0,
            'influenced_orders' => 0,
            'code_influenced_orders' => 0,
            'automatic_influenced_orders' => 0,
            'influenced_revenue_minor' => 0,
            'attributed_discount_minor' => 0,
            'reporting_currency' => null,
            'currency_count' => 0,
            'influenced_order_rate' => 0.0,
        ];
    }

    /**
     * @return array{issued_vouchers: int, redeemed_promotion_vouchers: int, active_promotion_vouchers: int}
     */
    private function emptyIssuedVoucherOverview(): array
    {
        return [
            'issued_vouchers' => 0,
            'redeemed_promotion_vouchers' => 0,
            'active_promotion_vouchers' => 0,
        ];
    }

    private function ordersAvailable(): bool
    {
        if (! class_exists(Order::class)) {
            return false;
        }

        try {
            $order = new Order;

            return $order->getConnection()->getSchemaBuilder()->hasTable($order->getTable());
        } catch (Throwable) {
            return false;
        }
    }

    private function labelFor(Promotion $promotion): string
    {
        if ($promotion->code !== null && $promotion->code !== '') {
            return "{$promotion->name} ({$promotion->code})";
        }

        return $promotion->name;
    }

    /**
     * @return list<array{promotion_id: string, name: string, code: string|null, discount: int}>
     */
    private function promotionAllocations(mixed $metadata): array
    {
        $allocations = data_get($metadata, 'discount_data.allocations');

        if (! is_array($allocations)) {
            return [];
        }

        $promotions = [];

        foreach ($allocations as $allocation) {
            if (! is_array($allocation) || ($allocation['provider_key'] ?? null) !== 'promotions') {
                continue;
            }

            $meta = $allocation['meta'] ?? null;
            $promotionId = is_array($meta) ? $this->normalizeString($meta['promotion_id'] ?? null) : null;
            $amount = $allocation['requested_amount'] ?? null;

            if ($promotionId === null || ! is_int($amount) || $amount <= 0) {
                continue;
            }

            $promotions[] = [
                'promotion_id' => $promotionId,
                'name' => $this->normalizeString($allocation['label'] ?? null) ?? 'Promotion',
                'code' => $this->normalizeString($allocation['code'] ?? null),
                'discount' => $amount,
            ];
        }

        return $promotions;
    }

    /**
     * @param  array{promotion_id: string, name: string, code: string|null, discount: int}  $promotionPayload
     */
    private function labelFromPromotionPayload(array $promotionPayload): string
    {
        $name = $promotionPayload['name'];
        $code = $promotionPayload['code'];

        return $code !== null ? "{$name} ({$code})" : $name;
    }

    private function normalizeString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = mb_trim($value);

        return $normalized !== '' ? $normalized : null;
    }

    /**
     * @return class-string<Model>|null
     */
    private function issuedVoucherModelClass(): ?string
    {
        return class_exists(Voucher::class) ? Voucher::class : null;
    }
}
