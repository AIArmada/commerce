<?php

declare(strict_types=1);

namespace AIArmada\FilamentSeating\Widgets;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentSeating\Resources\SeatMapResource;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class SeatMapOverview extends BaseWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return SeatMapResource::canViewAny() && OwnerUiScope::canCreate(ModelClassGuard::assertModelClass(app(MapsApi::class)->seatMapModelClass()));
    }

    protected function getStats(): array
    {
        $counts = app(MapsApi::class)->seatOverviewCounts();

        return [
            Stat::make('Seat Maps', $counts->seatMapCount),
            Stat::make('Total Seats', $counts->totalSeatCount),
            Stat::make('Blocked Seats', $counts->blockedSeatCount),
        ];
    }
}
