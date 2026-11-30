<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Widgets;

use AIArmada\FilamentInventory\Resources\InventoryLevelResource;
use AIArmada\Inventory\Features\Stock\Queries\StockLevelReport;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Collection;

final class AbcAnalysisChart extends ChartWidget
{
    protected ?string $heading = 'ABC Analysis';

    protected ?string $pollingInterval = null;

    protected static ?int $sort = 7;

    protected ?string $maxHeight = '300px';

    /** @var Collection<int, covariant array<string, mixed>>|null */
    private ?Collection $analysis = null;

    public static function canView(): bool
    {
        return config('filament-inventory.features.abc_analysis_chart', true)
            && InventoryLevelResource::canViewAny();
    }

    public function getDescription(): string
    {
        $analysis = $this->analysis();

        if ($analysis->isEmpty()) {
            return 'No valued inventory in the reporting currency.';
        }

        $classA = $analysis->where('classification', 'A');
        $classAPercent = round(($classA->count() / $analysis->count()) * 100, 1);
        $classAValuePercent = round((float) ($classA->last()['cumulative_percentage'] ?? 0), 1);

        return "Class A: {$classAPercent}% of displayed valued SKUs, {$classAValuePercent}% of total recorded value.";
    }

    protected function getData(): array
    {
        $analysis = $this->analysis();

        $classACounts = $analysis->where('classification', 'A')->count();
        $classBCounts = $analysis->where('classification', 'B')->count();
        $classCCounts = $analysis->where('classification', 'C')->count();

        return [
            'datasets' => [
                [
                    'label' => 'SKU Count',
                    'data' => [$classACounts, $classBCounts, $classCCounts],
                    'backgroundColor' => ['#10b981', '#f59e0b', '#ef4444'],
                ],
            ],
            'labels' => [
                'Class A',
                'Class B',
                'Class C',
            ],
        ];
    }

    protected function getType(): string
    {
        return 'doughnut';
    }

    /** @return Collection<int, covariant array<string, mixed>> */
    private function analysis(): Collection
    {
        return $this->analysis ??= app(StockLevelReport::class)->getAbcAnalysis();
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => [
                'legend' => [
                    'display' => true,
                    'position' => 'right',
                ],
            ],
        ];
    }
}
