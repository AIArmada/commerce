<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Widgets;

use AIArmada\CommerceSupport\Support\ConnectionDriver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentVouchers\Resources\VoucherUsageResource;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use Carbon\CarbonImmutable;
use Filament\Widgets\ChartWidget;
use Illuminate\Database\Connection;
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
        // The Livewire filter is tamperable input: only the offered ranges
        // are accepted, anything else falls back to the 30-day default so a
        // forged value cannot force a multi-million-iteration render.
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

        $usageQuery = VoucherUsage::query();

        /** @var Connection $connection */
        $connection = $usageQuery->getConnection();
        $driver = ConnectionDriver::name($connection);
        $dateExpression = match ($driver) {
            'sqlite' => 'date(used_at)',
            default => 'DATE(used_at)',
        };

        if (OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            $voucherQuery = Voucher::query()->select('id');

            $voucherQuery = OwnerQuery::applyToEloquentBuilder(
                $voucherQuery,
                OwnerContext::resolve(),
                OwnerScopeConfigFactory::fromConfig('vouchers.owner')->includeGlobal,
            );

            $usageQuery->whereIn('voucher_id', $voucherQuery);
        }

        /** @var Collection<string, object{date: string, count: int}> $redemptions */
        $redemptions = $usageQuery
            ->selectRaw("{$dateExpression} as date, COUNT(*) as count")
            ->where('used_at', '>=', $startDate)
            ->where('used_at', '<=', $endDate)
            ->groupByRaw($dateExpression)
            ->orderBy('date')
            ->get()
            ->keyBy('date');

        $result = collect();

        for ($date = $startDate->copy(); $date <= $endDate; $date = $date->addDay()) {
            $dateStr = $date->format('Y-m-d');
            $dateData = $redemptions->get($dateStr);
            $result->push([
                'date' => $date->format('M j'),
                'count' => $dateData !== null ? (int) data_get($dateData, 'count', 0) : 0,
            ]);
        }

        return $result;
    }
}
