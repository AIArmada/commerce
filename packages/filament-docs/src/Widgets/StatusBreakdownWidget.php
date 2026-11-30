<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Widgets;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\Cancelled;
use AIArmada\Docs\States\DocStatus;
use AIArmada\Docs\States\Draft;
use AIArmada\Docs\States\Overdue;
use AIArmada\Docs\States\Paid;
use AIArmada\Docs\States\PartiallyPaid;
use AIArmada\Docs\States\Pending;
use AIArmada\Docs\States\Refunded;
use AIArmada\Docs\States\Sent;
use Filament\Widgets\ChartWidget;

final class StatusBreakdownWidget extends ChartWidget
{
    public static function canView(): bool
    {
        return \AIArmada\FilamentDocs\Resources\DocResource::canViewAny();
    }

    protected ?string $heading = 'Document Status Breakdown';

    protected static ?int $sort = 3;

    protected function getData(): array
    {
        $query = OwnerUiScope::apply(Doc::query(), includeGlobal: false)
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->toBase();

        /** @var array<string, int> $counts */
        $counts = OwnerCache::rememberQuery(
            OwnerUiScope::resolveOwner(Doc::class),
            'filament-docs.status-breakdown',
            60,
            $query,
            fn (): array => $query->pluck('aggregate', 'status')->map(static fn (mixed $value): int => (int) $value)->all(),
        );

        /** @var array<int, class-string<DocStatus>> $statuses */
        $statuses = [
            Draft::class,
            Pending::class,
            Sent::class,
            Paid::class,
            PartiallyPaid::class,
            Overdue::class,
            Cancelled::class,
            Refunded::class,
        ];

        $labels = [];
        $data = [];
        $colors = [];

        foreach ($statuses as $status) {
            $count = $counts[DocStatus::normalize($status)] ?? 0;
            if ($count > 0) {
                $labels[] = DocStatus::labelFor($status);
                $data[] = $count;
                $colors[] = $this->getColorHex(DocStatus::colorFor($status));
            }
        }

        return [
            'datasets' => [
                [
                    'label' => 'Documents',
                    'data' => $data,
                    'backgroundColor' => $colors,
                ],
            ],
            'labels' => $labels,
        ];
    }

    protected function getType(): string
    {
        return 'doughnut';
    }

    protected function getOptions(): array
    {
        return [
            'plugins' => [
                'legend' => [
                    'position' => 'right',
                ],
            ],
        ];
    }

    private function getColorHex(string $color): string
    {
        return match ($color) {
            'gray' => '#6b7280',
            'warning' => '#f59e0b',
            'info' => '#3b82f6',
            'success' => '#10b981',
            'danger' => '#ef4444',
            'primary' => '#8b5cf6',
            default => '#6b7280',
        };
    }
}
