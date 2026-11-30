<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip\Widgets;

use AIArmada\Chip\Features\Payouts\Models\BankAccount;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentChip\Widgets\Concerns\RequiresChipOwnerContext;
use Filament\Widgets\ChartWidget;
use Illuminate\Database\Eloquent\Builder;

final class BankAccountStatusWidget extends ChartWidget
{
    use RequiresChipOwnerContext;

    protected ?string $heading = 'Bank Account Status';

    protected ?string $description = 'Distribution of bank account statuses';

    protected static ?int $sort = 13;

    protected ?string $maxHeight = '250px';

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $statuses = $this->getStatusCounts();

        return [
            'datasets' => [
                [
                    'data' => array_values($statuses),
                    'backgroundColor' => [
                        'rgba(16, 185, 129, 0.8)',
                        'rgba(245, 158, 11, 0.8)',
                        'rgba(239, 68, 68, 0.8)',
                        'rgba(107, 114, 128, 0.8)',
                    ],
                    'borderColor' => [
                        'rgb(16, 185, 129)',
                        'rgb(245, 158, 11)',
                        'rgb(239, 68, 68)',
                        'rgb(107, 114, 128)',
                    ],
                    'borderWidth' => 1,
                ],
            ],
            'labels' => array_keys($statuses),
        ];
    }

    protected function getType(): string
    {
        return 'doughnut';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOptions(): array
    {
        return [
            'plugins' => [
                'legend' => [
                    'position' => 'bottom',
                ],
            ],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function getStatusCounts(): array
    {
        $query = $this->scopedQuery(BankAccount::query())
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->toBase();

        $rows = OwnerCache::rememberQuery(
            OwnerContext::resolve(),
            'filament-chip.bank-account-status',
            60,
            $query,
            fn (): array => $query->get()->all(),
        );

        $counts = ['Active' => 0, 'Pending' => 0, 'Rejected' => 0, 'Other' => 0];

        foreach ($rows as $row) {
            $label = match ($row->status) {
                'active', 'approved' => 'Active',
                'pending', 'verifying' => 'Pending',
                'rejected', 'disabled' => 'Rejected',
                default => 'Other',
            };

            $counts[$label] += (int) $row->aggregate;
        }

        return $counts;
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function scopedQuery(Builder $query): Builder
    {
        $model = $query->getModel();

        if (method_exists($model, 'scopeForOwner')) {
            return $model->scopeForOwner($query);
        }

        return $query;
    }
}
