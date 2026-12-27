<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Queries;

use AIArmada\Cashier\Support\GatewayDetector;
use AIArmada\Cashier\Support\OwnerScopedQuery;
use AIArmada\Cashier\Support\UnifiedSubscription;
use AIArmada\CashierChip\Billing\Cashier as CashierChip;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Laravel\Cashier\Cashier as StripeCashier;
use Laravel\Cashier\Subscription;

final class BillingAnalyticsQuery
{
    public function __construct(private GatewayDetector $detector) {}

    /** @return array{count: int, mrrByCurrency: array<string, int>, countByGateway: array<string, int>, mrrByGateway: array<string, array<string, int>>} */
    public function activeSummary(): array
    {
        $summary = ['count' => 0, 'mrrByCurrency' => [], 'countByGateway' => [], 'mrrByGateway' => []];
        $now = CarbonImmutable::now();

        foreach ($this->detector->availableGateways() as $gateway) {
            $query = $this->subscriptions($gateway);
            $summary['countByGateway'][$gateway] = 0;
            $summary['mrrByGateway'][$gateway] = [];

            if ($query === null) {
                continue;
            }

            $query->with('items')
                ->where(fn (Builder $query): Builder => $query->whereNull('ends_at')->orWhere('ends_at', '>', $now))
                ->chunkById(200, function (Collection $models) use ($gateway, &$summary): void {
                    foreach ($models as $model) {
                        $subscription = $gateway === 'stripe'
                            ? UnifiedSubscription::fromStripe($model)
                            : UnifiedSubscription::fromChip($model);

                        if (! $subscription->status->isActive()) {
                            continue;
                        }

                        $currency = $subscription->currency;
                        $amount = $this->monthlyAmount($subscription);
                        $summary['count']++;
                        $summary['countByGateway'][$gateway]++;
                        $summary['mrrByCurrency'][$currency] = ($summary['mrrByCurrency'][$currency] ?? 0) + $amount;
                        $summary['mrrByGateway'][$gateway][$currency] = ($summary['mrrByGateway'][$gateway][$currency] ?? 0) + $amount;
                    }
                });
        }

        return $summary;
    }

    /**
     * Count active subscribers without hydrating subscription item models.
     *
     * Uses the same normalized status logic as activeSummary(), but selects
     * only the lifecycle columns required to decide whether a subscription is
     * active. This keeps dashboard counts bounded and avoids item N+1 loads.
     *
     * @return array{count: int, countByGateway: array<string, int>}
     */
    public function activeCount(): array
    {
        $counts = ['count' => 0, 'countByGateway' => []];
        $now = CarbonImmutable::now();

        foreach ($this->detector->availableGateways() as $gateway) {
            $query = $this->subscriptions($gateway);
            $counts['countByGateway'][$gateway] = 0;

            if ($query === null) {
                continue;
            }

            /** @var Model $model */
            $model = $query->getModel();
            $columns = [$model->getKeyName(), 'ends_at', 'trial_ends_at'];
            $columns[] = $gateway === 'stripe' ? 'stripe_status' : 'chip_status';

            $query->select($columns)
                ->without('items')
                ->where(fn (Builder $query): Builder => $query->whereNull('ends_at')->orWhere('ends_at', '>', $now))
                ->chunkById(200, function (Collection $models) use ($gateway, &$counts): void {
                    foreach ($models as $model) {
                        if (! UnifiedSubscription::isActiveModel($gateway, $model)) {
                            continue;
                        }

                        $counts['count']++;
                        $counts['countByGateway'][$gateway]++;
                    }
                });
        }

        return $counts;
    }

    /** @return array{current: int, previous: int} */
    public function cancellations(): array
    {
        $now = CarbonImmutable::now();
        $start = $now->startOfMonth();
        $previous = $start->subMonthNoOverflow();
        $counts = ['current' => 0, 'previous' => 0];

        foreach ($this->detector->availableGateways() as $gateway) {
            $query = $this->subscriptions($gateway);

            if ($query === null) {
                continue;
            }

            $counts['current'] += (clone $query)->whereBetween('ends_at', [$start, $now])->count();
            $counts['previous'] += (clone $query)->where('ends_at', '>=', $previous)->where('ends_at', '<', $start)->count();
        }

        return $counts;
    }

    public function subscriptions(string $gateway): ?Builder
    {
        if (! $this->detector->isAvailable($gateway)) {
            return null;
        }

        if ($gateway === 'stripe' && class_exists(Subscription::class)) {
            $model = StripeCashier::$subscriptionModel;

            if (! class_exists($model)) {
                return null;
            }

            return OwnerScopedQuery::apply($model::query());
        }

        if ($gateway === 'chip' && \class_exists(CashierChip::class)) {
            $model = CashierChip::$subscriptionModel;

            return OwnerScopedQuery::apply($model::query());
        }

        return null;
    }

    private function monthlyAmount(UnifiedSubscription $subscription): int
    {
        $count = max(1, $subscription->billingIntervalCount);

        return (int) round(match ($subscription->billingInterval) {
            'year' => $subscription->amount / (12 * $count),
            'week' => $subscription->amount * 52 / (12 * $count),
            'day' => $subscription->amount * 365 / (12 * $count),
            default => $subscription->amount / $count,
        });
    }
}
