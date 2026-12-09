<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Widgets;

use AIArmada\FilamentVouchers\Resources\VoucherUsageResource;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use Carbon\CarbonImmutable;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Collection;

final class RedemptionTrendChart extends ChartWidget
{
    public static function canView(): bool
    {
        return VoucherUsageResource::canViewAny();
    }

    public ?string $filter = '30';

    protected ?string $heading = 'Redemption Trend';

    protected ?string $description = 'Daily voucher redemptions over the last 30 days';

    protected static ?int $sort = 2;

    protected int | string | array $columnSpan = 'full';

    protected function getFilters(): array
    {
        return [
            '7' => 'Last 7 days',
            '14' => 'Last 14 days',
            '30' => 'Last 30 days',
            '90' => 'Last 90 days',
        ];
    }

    protected function getData(): array
    {
        $days = in_array($this->filter, ['7', '14', '30', '90'], true)
            ? (int) $this->filter
            : 30;

        $data = $this->getRedemptionData($days);

        return [
            'datasets' => [
                [
                    'label' => 'Redemptions',
                    'data' => $data->pluck('count')->toArray(),
                    'backgroundColor' => 'rgba(59, 130, 246, 0.5)',
                    'borderColor' => 'rgb(59, 130, 246)',
                    'borderWidth' => 2,
                    'fill' => true,
                    'tension' => 0.3,
                ],
            ],
            'labels' => $data->pluck('date')->toArray(),
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => [
                'legend' => [
                    'display' => false,
                ],
            ],
            'scales' => [
                'y' => [
                    'beginAtZero' => true,
                    'ticks' => [
                        'precision' => 0,
                    ],
                ],
            ],
        ];
    }

    /**
     * @return Collection<int, array{date: string, count: int}>
     */
    private function getRedemptionData(int $days): Collection
    {
        $startDate = CarbonImmutable::now()->subDays($days)->startOfDay();
        $endDate = CarbonImmutable::now()->endOfDay();

        $counts = app(LifecycleApi::class)->dailyRedemptionCounts($startDate, $endDate);

        $result = collect();

        for ($date = $startDate->copy(); $date <= $endDate; $date = $date->addDay()) {
            $result->push([
                'date' => $date->format('M j'),
                'count' => $counts[$date->format('Y-m-d')] ?? 0,
            ]);
        }

        return $result;
    }
}
