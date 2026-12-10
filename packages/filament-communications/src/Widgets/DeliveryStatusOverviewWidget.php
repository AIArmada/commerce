<?php

declare(strict_types=1);

namespace AIArmada\Filament\Communications\Widgets;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Communications\Features\Delivery\Api\DeliveryApi;
use AIArmada\Filament\Communications\Resources\CommunicationDeliveryResource;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

final class DeliveryStatusOverviewWidget extends StatsOverviewWidget
{
    public static function canView(): bool
    {
        return CommunicationDeliveryResource::canViewAny();
    }

    protected static ?int $sort = 1;

    protected ?string $pollingInterval = '60s';

    protected function getStats(): array
    {
        $totals = $this->cachedTotals();

        return [
            Stat::make('Pending', $totals['pending'])
                ->description('Awaiting delivery')
                ->descriptionIcon('heroicon-o-clock')
                ->color('gray'),
            Stat::make('Sent', $totals['sent'])
                ->description('Transmitted to provider')
                ->descriptionIcon('heroicon-o-paper-airplane')
                ->color('info'),
            Stat::make('Delivered', $totals['delivered'])
                ->description('Confirmed delivered')
                ->descriptionIcon('heroicon-o-check-circle')
                ->color('success'),
            Stat::make('Failed', $totals['failed'])
                ->description('Delivery failed')
                ->descriptionIcon('heroicon-o-x-circle')
                ->color('danger'),
            Stat::make('Suppressed', $totals['suppressed'])
                ->description('Suppressed or stopped')
                ->descriptionIcon('heroicon-o-no-symbol')
                ->color('warning'),
        ];
    }

    /**
     * @return array{pending: int, sent: int, delivered: int, failed: int, suppressed: int}
     */
    private function cachedTotals(): array
    {
        $modelClass = ModelClassGuard::assertModelClass(app(DeliveryApi::class)->deliveryModelClass());

        /** @var array{pending: int, sent: int, delivered: int, failed: int, suppressed: int} $totals */
        $totals = OwnerCache::remember(
            OwnerUiScope::resolveOwner($modelClass),
            'filament-communications.delivery-overview.totals',
            60,
            static fn (): array => app(DeliveryApi::class)->deliveryStatusTotals(),
        );

        return $totals;
    }

    protected function getColumns(): int
    {
        return 5;
    }
}
