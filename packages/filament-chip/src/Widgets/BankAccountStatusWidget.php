<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip\Widgets;

use AIArmada\Chip\Features\Payouts\Api\BankAccountOperations;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentChip\Widgets\Concerns\RequiresChipOwnerContext;
use Filament\Widgets\ChartWidget;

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
        return OwnerCache::remember(
            OwnerContext::resolve(),
            'filament-chip.bank-account-status',
            60,
            fn (): array => app(BankAccountOperations::class)->bankAccountStatusCounts(),
        );
    }
}
