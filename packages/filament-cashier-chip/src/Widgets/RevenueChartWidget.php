<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashierChip\Widgets;

use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\FilamentCashierChip\Concerns\InteractsWithCashierChipData;
use Carbon\CarbonImmutable;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Override;

final class RevenueChartWidget extends ChartWidget
{
    use InteractsWithCashierChipData;

    protected ?string $heading = 'Revenue Trend (Last 12 Months)';

    protected static ?int $sort = 4;

    protected int | string | array $columnSpan = 'full';

    protected ?string $pollingInterval = '120s';

    #[Override]
    public static function canView(): bool
    {
        return static::hasWidgetOwnerContext();
    }

    protected function getData(): array
    {
        $data = $this->getRevenueData();

        return [
            'datasets' => [
                [
                    'label' => 'MRR',
                    'data' => array_values($data['mrr']),
                    'backgroundColor' => 'rgba(59, 130, 246, 0.5)',
                    'borderColor' => 'rgb(59, 130, 246)',
                    'fill' => true,
                ],
                [
                    'label' => 'New Revenue',
                    'data' => array_values($data['new_revenue']),
                    'backgroundColor' => 'rgba(34, 197, 94, 0.5)',
                    'borderColor' => 'rgb(34, 197, 94)',
                    'fill' => true,
                ],
            ],
            'labels' => array_values($data['labels']),
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getOptions(): array
    {
        $currency = $this->safeCurrencyCode();

        return [
            'plugins' => [
                'legend' => [
                    'display' => true,
                ],
            ],
            'scales' => [
                'y' => [
                    'beginAtZero' => true,
                    'ticks' => [
                        'callback' => RawJs::make("function(value) { return '{$currency} ' + value.toLocaleString(); }"),
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array{labels: array<string>, mrr: array<int>, new_revenue: array<int>}
     */
    private function getRevenueData(): array
    {
        return $this->rememberWidgetValue('revenue.data', function (): array {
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

            $mrrSubscriptions = $this->subscriptionQuery()
                ->where('chip_status', SubscriptionStatus::Active->value)
                ->where('created_at', '<=', $lastMonth)
                ->where(function ($query) use ($firstMonth): void {
                    $query->whereNull('ends_at')
                        ->orWhere('ends_at', '>=', $firstMonth);
                })
                ->select($this->revenueColumns())
                ->with('items:id,subscription_id,unit_amount,quantity')
                ->lazyById(500);

            $newSubscriptions = $this->subscriptionQuery()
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

            $mrr = array_map(static fn (int $amount): int => intdiv($amount, 100), $mrr);
            $newRevenue = array_map(static fn (int $amount): int => intdiv($amount, 100), $newRevenue);

            return [
                'labels' => $labels,
                'mrr' => $mrr,
                'new_revenue' => $newRevenue,
            ];
        });
    }

    private function monthlyGrossAmount(Subscription $subscription): int
    {
        return $this->normalizeToMonthly(
            $subscription->items->sum(fn ($item): int => $item->totalAmount()),
            $subscription->billing_interval ?? 'month',
            $subscription->billing_interval_count ?? 1,
        );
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
