<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\Subscriptions\Api;

use AIArmada\CashierChip\Data\SubscriptionData;
use AIArmada\CommerceSupport\Data\RecordReference;
use Carbon\CarbonImmutable;

interface SubscriptionsApi
{
    public function subscriptionModelClass(): string;

    public function subscriptionOnTrial(?CarbonImmutable $trialEndsAt): bool;

    public function subscriptionOnGracePeriod(?CarbonImmutable $endsAt): bool;

    public function subscriptionCanceled(?CarbonImmutable $endsAt): bool;

    public function subscriptionEnded(?CarbonImmutable $endsAt): bool;

    public function subscriptionPaused(?string $chipStatus): bool;

    public function subscriptionActive(?string $chipStatus, ?CarbonImmutable $endsAt): bool;

    public function subscriptionHasDiscount(?string $couponId): bool;

    public function subscriptionHasSinglePrice(?string $chipPrice): bool;

    public function subscriptionItemTotalAmount(?int $unitAmount, ?int $quantity): int;

    public function cancelSubscription(string $subscriptionId): SubscriptionData;

    public function cancelSubscriptionNow(string $subscriptionId): SubscriptionData;

    public function resumeSubscription(string $subscriptionId): SubscriptionData;

    public function pauseSubscription(string $subscriptionId): SubscriptionData;

    public function unpauseSubscription(string $subscriptionId): SubscriptionData;

    public function extendSubscriptionTrial(string $subscriptionId, CarbonImmutable $trialEndsAt): SubscriptionData;

    public function endSubscriptionTrial(string $subscriptionId): SubscriptionData;

    public function swapSubscriptionPlan(string $subscriptionId, string $price): SubscriptionData;

    public function updateSubscriptionQuantity(string $subscriptionId, int $quantity): SubscriptionData;

    public function syncSubscriptionChipStatus(string $subscriptionId): SubscriptionData;

    public function incrementSubscriptionItemQuantity(string $itemId): void;

    public function decrementSubscriptionItemQuantity(string $itemId): void;

    public function updateSubscriptionItemQuantity(string $itemId, int $quantity): void;

    /**
     * @param  array<string, mixed>  $options
     */
    public function swapSubscriptionItemPrice(string $itemId, string $price, array $options = []): void;

    public function cancelBillableSubscription(RecordReference $billable, string $subscriptionId): bool;

    public function resumeBillableSubscription(RecordReference $billable, string $subscriptionId): bool;

    public function activeSubscriptionCountForBillable(RecordReference $billable): int;

    public function activeSubscriptionCount(): int;

    public function trialingSubscriptionCount(): int;

    public function previousActiveSubscriptionCount(CarbonImmutable $createdBefore): int;

    /**
     * @param  list<CarbonImmutable>  $monthEnds
     * @return list<int>
     */
    public function activeAndTrialingSubscriptionCountsAtMonthEnds(array $monthEnds): array;

    /**
     * @return array{trials: int, past_due: int, grace: int, incomplete: int, unpaid: int}
     */
    public function attentionSubscriptionCounts(CarbonImmutable $now, CarbonImmutable $inThreeDays): array;

    public function subscriptionChurnRateForMonth(CarbonImmutable $startOfMonth, CarbonImmutable $endOfMonth): float;

    public function trialConversionRateForMonth(CarbonImmutable $startOfMonth, CarbonImmutable $endOfMonth): float;

    /** @return array<string, int> */
    public function subscriptionStatusCounts(): array;

    public function currentMonthlyRecurringRevenue(): int;

    public function previousMonthlyRecurringRevenue(CarbonImmutable $createdBefore): int;

    /** @return list<int> */
    public function monthlyRecurringRevenueChart(): array;

    /**
     * @return array{labels: list<string>, mrr: list<int>, new_revenue: list<int>}
     */
    public function revenueChartData(): array;

    public function monthlySubscriptionNetAmount(string $subscriptionId): int;

    public function monthlySubscriptionGrossAmount(string $subscriptionId): int;

    public function normalizeSubscriptionAmountToMonthly(int $amount, string $interval, int $count): int;
}
