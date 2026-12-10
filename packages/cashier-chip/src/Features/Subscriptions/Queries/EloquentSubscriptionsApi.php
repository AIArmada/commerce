<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\Subscriptions\Queries;

use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Data\SubscriptionData;
use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Features\Subscriptions\Actions\UpdateSubscriptionItems;
use AIArmada\CashierChip\Features\Subscriptions\Actions\UpdateSubscriptionLifecycle;
use AIArmada\CashierChip\Features\Subscriptions\Api\SubscriptionsApi;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\CashierChip\Features\Subscriptions\Models\SubscriptionItem;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use LogicException;

final readonly class EloquentSubscriptionsApi implements SubscriptionsApi
{
    public function __construct(
        private UpdateSubscriptionLifecycle $lifecycle,
        private UpdateSubscriptionItems $items,
    ) {}

    public function subscriptionModelClass(): string
    {
        return Cashier::$subscriptionModel;
    }

    public function subscriptionOnTrial(?CarbonImmutable $trialEndsAt): bool
    {
        return $trialEndsAt !== null && $trialEndsAt->isFuture();
    }

    public function subscriptionOnGracePeriod(?CarbonImmutable $endsAt): bool
    {
        return $endsAt !== null && $endsAt->isFuture();
    }

    public function subscriptionCanceled(?CarbonImmutable $endsAt): bool
    {
        return $endsAt !== null;
    }

    public function subscriptionEnded(?CarbonImmutable $endsAt): bool
    {
        return $this->subscriptionCanceled($endsAt) && ! $this->subscriptionOnGracePeriod($endsAt);
    }

    public function subscriptionPaused(?string $chipStatus): bool
    {
        return $chipStatus === SubscriptionStatus::Paused->value;
    }

    public function subscriptionActive(?string $chipStatus, ?CarbonImmutable $endsAt): bool
    {
        $status = $chipStatus !== null ? SubscriptionStatus::tryFrom($chipStatus) : null;

        return ! $this->subscriptionEnded($endsAt)
            && ! $this->subscriptionPaused($chipStatus)
            && (! Cashier::$deactivateIncomplete || $status !== SubscriptionStatus::Incomplete)
            && $status !== SubscriptionStatus::IncompleteExpired
            && (! Cashier::$deactivatePastDue || $status !== SubscriptionStatus::PastDue)
            && $status !== SubscriptionStatus::Unpaid;
    }

    public function subscriptionHasDiscount(?string $couponId): bool
    {
        return $couponId !== null;
    }

    public function subscriptionHasSinglePrice(?string $chipPrice): bool
    {
        return $chipPrice !== null;
    }

    public function subscriptionItemTotalAmount(?int $unitAmount, ?int $quantity): int
    {
        $amount = $unitAmount ?? 0;
        $itemQuantity = $quantity ?? 1;

        if ($amount < 0 || $itemQuantity < 1 || $amount > intdiv(PHP_INT_MAX, $itemQuantity)) {
            throw new InvalidArgumentException('Subscription item total exceeds the supported range.');
        }

        return $amount * $itemQuantity;
    }

    public function cancelSubscription(string $subscriptionId): SubscriptionData
    {
        $subscription = $this->guardedSubscription($subscriptionId);

        if ($subscription->canceled()) {
            return $this->snapshot($subscription);
        }

        return $this->snapshot($this->lifecycle->cancel($subscription));
    }

    public function cancelSubscriptionNow(string $subscriptionId): SubscriptionData
    {
        $subscription = $this->guardedSubscription($subscriptionId);

        if ($subscription->ended()) {
            return $this->snapshot($subscription);
        }

        $this->lifecycle->markAsCanceled($subscription);

        return $this->snapshot($subscription->refresh());
    }

    public function resumeSubscription(string $subscriptionId): SubscriptionData
    {
        $subscription = $this->guardedSubscription($subscriptionId);

        if (! $subscription->onGracePeriod()) {
            return $this->snapshot($subscription);
        }

        return $this->snapshot($this->lifecycle->resume($subscription));
    }

    public function pauseSubscription(string $subscriptionId): SubscriptionData
    {
        $subscription = $this->guardedSubscription($subscriptionId);

        if ($subscription->paused() || ! $subscription->active()) {
            return $this->snapshot($subscription);
        }

        return $this->snapshot($this->lifecycle->pause($subscription));
    }

    public function unpauseSubscription(string $subscriptionId): SubscriptionData
    {
        $subscription = $this->guardedSubscription($subscriptionId);

        if (! $subscription->paused()) {
            return $this->snapshot($subscription);
        }

        return $this->snapshot($this->lifecycle->unpause($subscription));
    }

    public function extendSubscriptionTrial(string $subscriptionId, CarbonImmutable $trialEndsAt): SubscriptionData
    {
        $subscription = $this->guardedSubscription($subscriptionId);

        return $this->snapshot($this->lifecycle->extendTrial($subscription, $trialEndsAt));
    }

    public function endSubscriptionTrial(string $subscriptionId): SubscriptionData
    {
        $subscription = $this->guardedSubscription($subscriptionId);

        return $this->snapshot($this->lifecycle->endTrial($subscription));
    }

    public function swapSubscriptionPlan(string $subscriptionId, string $price): SubscriptionData
    {
        $subscription = $this->guardedSubscription($subscriptionId);

        if (! $subscription->active() && ! $subscription->onTrial()) {
            return $this->snapshot($subscription);
        }

        return $this->snapshot($this->items->swap($subscription, $price));
    }

    public function updateSubscriptionQuantity(string $subscriptionId, int $quantity): SubscriptionData
    {
        $subscription = $this->guardedSubscription($subscriptionId);

        if (! $subscription->hasSinglePrice()) {
            return $this->snapshot($subscription);
        }

        return $this->snapshot($this->items->updateQuantity($subscription, $quantity));
    }

    public function syncSubscriptionChipStatus(string $subscriptionId): SubscriptionData
    {
        $subscription = $this->guardedSubscription($subscriptionId);

        $this->lifecycle->syncChipStatus($subscription);

        return $this->snapshot($subscription->refresh());
    }

    public function incrementSubscriptionItemQuantity(string $itemId): void
    {
        $item = $this->guardedItem($itemId);

        $this->items->updateItemQuantity($item, ((int) ($item->quantity ?? 0)) + 1);
    }

    public function decrementSubscriptionItemQuantity(string $itemId): void
    {
        $item = $this->guardedItem($itemId);

        $this->items->updateItemQuantity($item, max(1, ((int) ($item->quantity ?? 1)) - 1));
    }

    public function updateSubscriptionItemQuantity(string $itemId, int $quantity): void
    {
        $item = $this->guardedItem($itemId);

        $this->items->updateItemQuantity($item, $quantity);
    }

    public function swapSubscriptionItemPrice(string $itemId, string $price, array $options = []): void
    {
        $item = $this->guardedItem($itemId);

        $this->items->swapItem($item, $price, $options);
    }

    public function cancelBillableSubscription(RecordReference $billable, string $subscriptionId): bool
    {
        $subscription = $this->billableSubscription($billable, $subscriptionId);

        if ($subscription === null) {
            return false;
        }

        $this->lifecycle->cancel($subscription);

        return true;
    }

    public function resumeBillableSubscription(RecordReference $billable, string $subscriptionId): bool
    {
        $subscription = $this->billableSubscription($billable, $subscriptionId);

        if ($subscription === null) {
            return false;
        }

        $this->lifecycle->resume($subscription);

        return true;
    }

    public function activeSubscriptionCountForBillable(RecordReference $billable): int
    {
        return Subscription::query()
            ->where('billable_type', $billable->type)
            ->where('billable_id', $billable->id)
            ->whereActive()
            ->count();
    }

    public function activeSubscriptionCount(): int
    {
        return $this->ownerScopedSubscriptionQuery()
            ->whereActive()
            ->whereNotOnTrial()
            ->count();
    }

    public function trialingSubscriptionCount(): int
    {
        return $this->ownerScopedSubscriptionQuery()
            ->whereOnTrial()
            ->count();
    }

    public function previousActiveSubscriptionCount(CarbonImmutable $createdBefore): int
    {
        return $this->ownerScopedSubscriptionQuery()
            ->where('chip_status', SubscriptionStatus::Active->value)
            ->where('created_at', '<', $createdBefore)
            ->count();
    }

    public function activeAndTrialingSubscriptionCountsAtMonthEnds(array $monthEnds): array
    {
        $counts = [];

        foreach ($monthEnds as $endOfMonth) {
            $counts[] = $this->ownerScopedSubscriptionQuery()
                ->where('created_at', '<=', $endOfMonth)
                ->where(function (Builder $query) use ($endOfMonth): void {
                    $query->whereNull('ends_at')
                        ->orWhere('ends_at', '>=', $endOfMonth);
                })
                ->whereIn('chip_status', [SubscriptionStatus::Active->value, SubscriptionStatus::Trialing->value])
                ->count();
        }

        return $counts;
    }

    public function attentionSubscriptionCounts(CarbonImmutable $now, CarbonImmutable $inThreeDays): array
    {
        $row = $this->ownerScopedSubscriptionQuery()
            ->selectRaw('COUNT(CASE WHEN trial_ends_at >= ? AND trial_ends_at <= ? AND chip_status = ? THEN 1 END) AS trials_ending', [$now, $inThreeDays, SubscriptionStatus::Trialing->value])
            ->selectRaw('COUNT(CASE WHEN chip_status = ? THEN 1 END) AS past_due', [SubscriptionStatus::PastDue->value])
            ->selectRaw('COUNT(CASE WHEN ends_at >= ? AND ends_at <= ? THEN 1 END) AS grace_ending', [$now, $inThreeDays])
            ->selectRaw('COUNT(CASE WHEN chip_status = ? THEN 1 END) AS incomplete', [SubscriptionStatus::Incomplete->value])
            ->selectRaw('COUNT(CASE WHEN chip_status = ? THEN 1 END) AS unpaid', [SubscriptionStatus::Unpaid->value])
            ->first();

        return [
            'trials' => (int) ($row?->getAttribute('trials_ending') ?? 0),
            'past_due' => (int) ($row?->getAttribute('past_due') ?? 0),
            'grace' => (int) ($row?->getAttribute('grace_ending') ?? 0),
            'incomplete' => (int) ($row?->getAttribute('incomplete') ?? 0),
            'unpaid' => (int) ($row?->getAttribute('unpaid') ?? 0),
        ];
    }

    public function subscriptionChurnRateForMonth(CarbonImmutable $startOfMonth, CarbonImmutable $endOfMonth): float
    {
        $startCount = $this->ownerScopedSubscriptionQuery()
            ->where('created_at', '<', $startOfMonth)
            ->where(function (Builder $query) use ($startOfMonth): void {
                $query->whereNull('ends_at')
                    ->orWhere('ends_at', '>=', $startOfMonth);
            })
            ->whereIn('chip_status', [SubscriptionStatus::Active->value, SubscriptionStatus::Trialing->value])
            ->count();

        if ($startCount === 0) {
            return 0.0;
        }

        $churned = $this->ownerScopedSubscriptionQuery()
            ->whereNotNull('ends_at')
            ->whereBetween('ends_at', [$startOfMonth, $endOfMonth])
            ->count();

        return ($churned / $startCount) * 100;
    }

    public function trialConversionRateForMonth(CarbonImmutable $startOfMonth, CarbonImmutable $endOfMonth): float
    {
        $row = $this->ownerScopedSubscriptionQuery()
            ->selectRaw('COUNT(*) AS trials_ended, COUNT(CASE WHEN chip_status = ? AND ends_at IS NULL THEN 1 END) AS converted', [SubscriptionStatus::Active->value])
            ->whereNotNull('trial_ends_at')
            ->whereBetween('trial_ends_at', [$startOfMonth, $endOfMonth])
            ->first();

        $trialsEnded = (int) ($row?->getAttribute('trials_ended') ?? 0);

        if ($trialsEnded === 0) {
            return 0.0;
        }

        $converted = (int) ($row?->getAttribute('converted') ?? 0);

        return ($converted / $trialsEnded) * 100;
    }

    public function subscriptionStatusCounts(): array
    {
        $statuses = [
            SubscriptionStatus::Active->value,
            SubscriptionStatus::Trialing->value,
            SubscriptionStatus::Canceled->value,
            SubscriptionStatus::PastDue->value,
            SubscriptionStatus::Paused->value,
            SubscriptionStatus::Incomplete->value,
        ];

        $grouped = $this->ownerScopedSubscriptionQuery()
            ->whereIn('chip_status', $statuses)
            ->toBase()
            ->selectRaw('chip_status, COUNT(*) AS aggregate')
            ->groupBy('chip_status')
            ->pluck('aggregate', 'chip_status');

        $counts = [];

        foreach ($statuses as $status) {
            $counts[$status] = (int) ($grouped[$status] ?? 0);
        }

        return $counts;
    }

    public function currentMonthlyRecurringRevenue(): int
    {
        return $this->ownerScopedSubscriptionQuery()
            ->whereActive()
            ->select($this->mrrColumns())
            ->with('items:id,subscription_id,unit_amount,quantity')
            ->lazyById(500)
            ->sum(fn (Subscription $subscription): int => $this->monthlyNetAmount($subscription));
    }

    public function previousMonthlyRecurringRevenue(CarbonImmutable $createdBefore): int
    {
        return $this->ownerScopedSubscriptionQuery()
            ->where('chip_status', SubscriptionStatus::Active->value)
            ->where('created_at', '<', $createdBefore)
            ->select($this->mrrColumns())
            ->with('items:id,subscription_id,unit_amount,quantity')
            ->lazyById(500)
            ->sum(fn (Subscription $subscription): int => $this->monthlyNetAmount($subscription));
    }

    public function monthlyRecurringRevenueChart(): array
    {
        $firstMonth = CarbonImmutable::now()->subMonths(5)->startOfMonth();

        $months = [];

        for ($i = 5; $i >= 0; $i--) {
            $date = CarbonImmutable::now()->subMonths($i);
            $months[] = [$date->startOfMonth(), $date->endOfMonth()];
        }

        $chart = array_fill(0, count($months), 0);

        $subscriptions = $this->ownerScopedSubscriptionQuery()
            ->where('chip_status', SubscriptionStatus::Active->value)
            ->where('created_at', '<=', CarbonImmutable::now()->endOfMonth())
            ->where(function (Builder $query) use ($firstMonth): void {
                $query->whereNull('ends_at')
                    ->orWhere('ends_at', '>=', $firstMonth);
            })
            ->select($this->mrrColumns())
            ->with('items:id,subscription_id,unit_amount,quantity')
            ->lazyById(500);

        foreach ($subscriptions as $subscription) {
            $amount = $this->monthlyNetAmount($subscription);

            foreach ($months as $index => [$startOfMonth, $endOfMonth]) {
                if ($subscription->created_at <= $endOfMonth
                    && ($subscription->ends_at === null || $subscription->ends_at >= $startOfMonth)) {
                    $chart[$index] += $amount;
                }
            }
        }

        return array_values(array_map(static fn (int $amount): int => intdiv($amount, 100), $chart));
    }

    public function revenueChartData(): array
    {
        $labels = [];
        $firstMonth = CarbonImmutable::now()->subMonths(11)->startOfMonth();
        $lastMonth = CarbonImmutable::now()->endOfMonth();

        $months = [];

        for ($i = 11; $i >= 0; $i--) {
            $date = CarbonImmutable::now()->subMonths($i);
            $labels[] = $date->format('M Y');
            $months[] = [$date->startOfMonth(), $date->endOfMonth()];
        }

        $mrr = array_fill(0, count($months), 0);
        $newRevenue = array_fill(0, count($months), 0);

        $mrrSubscriptions = $this->ownerScopedSubscriptionQuery()
            ->where('chip_status', SubscriptionStatus::Active->value)
            ->where('created_at', '<=', $lastMonth)
            ->where(function (Builder $query) use ($firstMonth): void {
                $query->whereNull('ends_at')
                    ->orWhere('ends_at', '>=', $firstMonth);
            })
            ->select($this->revenueColumns())
            ->with('items:id,subscription_id,unit_amount,quantity')
            ->lazyById(500);

        $newSubscriptions = $this->ownerScopedSubscriptionQuery()
            ->whereBetween('created_at', [$firstMonth, $lastMonth])
            ->select($this->revenueColumns())
            ->with('items:id,subscription_id,unit_amount,quantity')
            ->lazyById(500);

        foreach ($mrrSubscriptions as $subscription) {
            $amount = $this->monthlyGrossAmount($subscription);

            foreach ($months as $index => [$startOfMonth, $endOfMonth]) {
                if ($subscription->created_at <= $endOfMonth
                    && ($subscription->ends_at === null || $subscription->ends_at >= $startOfMonth)) {
                    $mrr[$index] += $amount;
                }
            }
        }

        foreach ($newSubscriptions as $subscription) {
            foreach ($months as $index => [$startOfMonth, $endOfMonth]) {
                if ($subscription->created_at >= $startOfMonth && $subscription->created_at <= $endOfMonth) {
                    $newRevenue[$index] += $this->monthlyGrossAmount($subscription);

                    break;
                }
            }
        }

        return [
            'labels' => $labels,
            'mrr' => array_values(array_map(static fn (int $amount): int => intdiv($amount, 100), $mrr)),
            'new_revenue' => array_values(array_map(static fn (int $amount): int => intdiv($amount, 100), $newRevenue)),
        ];
    }

    public function monthlySubscriptionNetAmount(string $subscriptionId): int
    {
        $subscription = Subscription::query()->findOrFail($subscriptionId);
        $subscription->loadMissing('items');

        return $this->monthlyNetAmount($subscription);
    }

    public function monthlySubscriptionGrossAmount(string $subscriptionId): int
    {
        $subscription = Subscription::query()->findOrFail($subscriptionId);
        $subscription->loadMissing('items');

        return $this->monthlyGrossAmount($subscription);
    }

    public function normalizeSubscriptionAmountToMonthly(int $amount, string $interval, int $count): int
    {
        return $this->normalizeToMonthly($amount, $interval, $count);
    }

    private function guardedSubscription(string $subscriptionId): Subscription
    {
        if (! OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled) {
            return Subscription::query()->findOrFail($subscriptionId);
        }

        $guarded = OwnerWriteGuard::findOrFailForOwner(
            Subscription::class,
            $subscriptionId,
            includeGlobal: OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->includeGlobal,
            message: 'Subscription is not accessible in the current owner scope.',
        );

        if (! $guarded instanceof Subscription) {
            throw new LogicException('Guarded subscription must be a CHIP subscription.');
        }

        return $guarded;
    }

    private function guardedItem(string $itemId): SubscriptionItem
    {
        if (! OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled) {
            return SubscriptionItem::query()->findOrFail($itemId);
        }

        $guarded = OwnerWriteGuard::findOrFailForOwner(
            SubscriptionItem::class,
            $itemId,
            includeGlobal: OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->includeGlobal,
            message: 'Subscription item is not accessible in the current owner scope.',
        );

        if (! $guarded instanceof SubscriptionItem) {
            throw new LogicException('Guarded subscription item must be a CHIP subscription item.');
        }

        return $guarded;
    }

    private function billableSubscription(RecordReference $billable, string $subscriptionId): ?Subscription
    {
        return Subscription::query()
            ->where('billable_type', $billable->type)
            ->where('billable_id', $billable->id)
            ->whereKey($subscriptionId)
            ->first();
    }

    /**
     * @return Builder<Subscription>
     */
    private function ownerScopedSubscriptionQuery(): Builder
    {
        /** @var Builder<Subscription> $query */
        $query = Subscription::query();

        return OwnerUiScope::apply($query, includeGlobal: false);
    }

    private function snapshot(Subscription $subscription): SubscriptionData
    {
        return new SubscriptionData(
            id: (string) $subscription->getKey(),
            type: (string) $subscription->type,
            chip_status: $subscription->chip_status->value,
            chip_price: $subscription->chip_price,
            quantity: $subscription->quantity,
            trial_ends_at: $subscription->trial_ends_at,
            ends_at: $subscription->ends_at,
        );
    }

    private function monthlyNetAmount(Subscription $subscription): int
    {
        $interval = $subscription->billing_interval ?? 'month';
        $count = $subscription->billing_interval_count ?? 1;

        $monthlyAmount = $this->normalizeToMonthly(
            $subscription->items->sum(fn (SubscriptionItem $item): int => $item->totalAmount()),
            $interval,
            $count,
        );

        if ($subscription->hasDiscount()) {
            $monthlyAmount -= $this->normalizeToMonthly(
                (int) ($subscription->coupon_discount ?? 0),
                $interval,
                $count,
            );
        }

        return max(0, $monthlyAmount);
    }

    private function monthlyGrossAmount(Subscription $subscription): int
    {
        return $this->normalizeToMonthly(
            $subscription->items->sum(fn (SubscriptionItem $item): int => $item->totalAmount()),
            $subscription->billing_interval ?? 'month',
            $subscription->billing_interval_count ?? 1,
        );
    }

    private function normalizeToMonthly(int $amount, string $interval, int $count): int
    {
        $count = max(1, $count);

        $multiplier = match ($interval) {
            'day' => 30 / $count,
            'week' => 4.33 / $count,
            'month' => 1 / $count,
            'year' => 1 / (12 * $count),
            default => 1,
        };

        return (int) round($amount * $multiplier);
    }

    /**
     * @return list<string>
     */
    private function mrrColumns(): array
    {
        return [
            'id',
            'billing_interval',
            'billing_interval_count',
            'chip_status',
            'coupon_id',
            'coupon_discount',
            'created_at',
            'ends_at',
        ];
    }

    /**
     * @return list<string>
     */
    private function revenueColumns(): array
    {
        return [
            'id',
            'billing_interval',
            'billing_interval_count',
            'quantity',
            'chip_status',
            'created_at',
            'ends_at',
        ];
    }
}
