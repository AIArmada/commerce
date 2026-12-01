<?php

declare(strict_types=1);

namespace AIArmada\FilamentPricing\Widgets;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentPricing\Resources\PriceListResource;
use AIArmada\Promotions\Models\Promotion;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

final class PricingStatsWidget extends BaseWidget
{
    public static function canView(): bool
    {
        return PriceListResource::canViewAny();
    }

    protected ?string $pollingInterval = '30s';

    protected function getStats(): array
    {
        $activePriceLists = PriceListResource::getEloquentQuery()
            ->active()
            ->count();

        $stats = [
            Stat::make('Active Price Lists', number_format($activePriceLists))
                ->description('Currently active')
                ->descriptionIcon('heroicon-m-currency-dollar')
                ->color('info'),
        ];

        if (class_exists(Promotion::class)) {
            $promotionQuery = Promotion::query();

            if (OwnerScopeConfigFactory::fromConfig('promotions.owner')->enabled) {
                $owner = OwnerContext::resolve();
                OwnerContext::assertResolvedOrExplicitGlobal($owner);
                $promotionQuery = $promotionQuery->forOwner(
                    $owner,
                    OwnerScopeConfigFactory::fromConfig('promotions.owner')->includeGlobal,
                );
            }

            $activePromotions = (clone $promotionQuery)->active()->count();
            $totalPromotionUsage = $promotionQuery->sum('usage_count');

            $stats[] = Stat::make('Active Promotions', number_format($activePromotions))
                ->description('Running promotions')
                ->descriptionIcon('heroicon-m-gift')
                ->color('success');

            $stats[] = Stat::make('Promotion Uses', number_format((int) $totalPromotionUsage))
                ->description('Total redemptions')
                ->descriptionIcon('heroicon-m-receipt-percent')
                ->color('warning');
        }

        return $stats;
    }
}
