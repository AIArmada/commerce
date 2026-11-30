<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Widgets;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\DocStatus;
use AIArmada\Docs\States\Paid;
use Carbon\CarbonImmutable;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\DB;

final class RevenueChartWidget extends ChartWidget
{
    public static function canView(): bool
    {
        return \AIArmada\FilamentDocs\Resources\DocResource::canViewAny();
    }

    protected ?string $heading = 'Revenue (Last 30 Days)';

    protected static ?int $sort = 4;

    protected function getData(): array
    {
        $today = CarbonImmutable::now()->startOfDay();
        $startDate = $today->subDays(29);

        $dates = [];
        $labels = [];

        for ($i = 0; $i < 30; $i++) {
            $date = $startDate->addDays($i);
            $dates[] = $date->format('Y-m-d');
            $labels[] = $date->format('M d');
        }

        $currency = MoneyFormatter::normalizeCurrency((string) config('docs.defaults.currency', 'MYR'));

        $query = OwnerUiScope::apply(Doc::query(), includeGlobal: false)
            ->where('status', DocStatus::normalize(Paid::class))
            ->where('currency', $currency)
            ->whereBetween('paid_at', [$startDate, $today->endOfDay()])
            ->selectRaw('DATE(paid_at) as paid_date, SUM(total_minor) as total_minor_sum')
            ->groupBy(DB::raw('DATE(paid_at)'))
            ->toBase();

        $totalsByDate = OwnerCache::rememberQuery(
            OwnerUiScope::resolveOwner(Doc::class),
            'filament-docs.revenue-chart',
            60,
            $query,
            fn (): array => $query->pluck('total_minor_sum', 'paid_date')->map(fn (mixed $value): int => (int) $value)->all(),
        );

        $scale = 10 ** MoneyFormatter::precisionFor($currency);
        $data = array_map(
            static fn (string $date): float => ($totalsByDate[$date] ?? 0) / $scale,
            $dates,
        );

        return [
            'datasets' => [
                [
                    'label' => 'Revenue (' . $currency . ')',
                    'data' => $data,
                    'fill' => true,
                    'borderColor' => '#10b981',
                    'backgroundColor' => 'rgba(16, 185, 129, 0.1)',
                    'tension' => 0.4,
                ],
            ],
            'labels' => $labels,
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getOptions(): array
    {
        $currencyPrefix = MoneyFormatter::normalizeCurrency((string) config('docs.defaults.currency', 'MYR')) . ' ';

        return [
            'scales' => [
                'y' => [
                    'beginAtZero' => true,
                    'ticks' => [
                        'callback' => RawJs::make('function(value) { return ' . json_encode($currencyPrefix) . ' + value.toLocaleString(); }'),
                    ],
                ],
            ],
            'plugins' => [
                'legend' => [
                    'display' => false,
                ],
            ],
        ];
    }
}
