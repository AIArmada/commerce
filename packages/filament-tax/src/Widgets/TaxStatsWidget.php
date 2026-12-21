<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Widgets;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\ExemptableEntityQuery;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

final class TaxStatsWidget extends BaseWidget
{
    protected ?string $pollingInterval = '30s';

    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        $actor = Filament::auth()->user();

        return $actor !== null
            && FilamentGate::allowsFor($actor, 'viewAny', TaxZone::class)
            && FilamentGate::allowsFor($actor, 'viewAny', TaxRate::class)
            && FilamentGate::allowsFor($actor, 'viewAny', TaxClass::class)
            && FilamentGate::allowsFor($actor, 'viewAny', TaxExemption::class);
    }

    protected function getStats(): array
    {
        $stats = $this->getAggregatedStats();

        return [
            Stat::make('Tax Zones', number_format($stats['zones']))
                ->description('Active zones')
                ->descriptionIcon('heroicon-m-globe-alt')
                ->color('info'),

            Stat::make('Tax Rates', number_format($stats['rates']))
                ->description('Configured rates')
                ->descriptionIcon('heroicon-m-receipt-percent')
                ->color('success'),

            Stat::make('Tax Classes', number_format($stats['classes']))
                ->description('Product categories')
                ->descriptionIcon('heroicon-m-tag')
                ->color('warning'),

            Stat::make('Active Exemptions', number_format($stats['exemptions']))
                ->description('Approved & valid')
                ->descriptionIcon('heroicon-m-shield-check')
                ->color('gray'),
        ];
    }

    /**
     * Fetch active counts for each tax aggregate.
     * All queries are scoped by owner via OwnerScope to prevent cross-tenant data leakage.
     *
     * @return array{zones: int, rates: int, classes: int, exemptions: int}
     */
    private function getAggregatedStats(): array
    {
        return OwnerCache::remember(
            OwnerUiScope::resolveOwner(TaxExemption::class),
            'filament-tax.dashboard-stats',
            CarbonImmutable::now()->addSeconds(30),
            fn (): array => $this->computeAggregatedStats(),
        );
    }

    /**
     * @return array{zones: int, rates: int, classes: int, exemptions: int}
     */
    private function computeAggregatedStats(): array
    {
        $zoneCount = OwnerUiScope::apply(TaxZone::query(), includeGlobal: false)
            ->where('is_active', true)
            ->count();

        $rateCount = OwnerUiScope::apply(TaxRate::query(), includeGlobal: false)
            ->where('is_active', true)
            ->count();

        $classCount = OwnerUiScope::apply(TaxClass::query(), includeGlobal: false)
            ->where('is_active', true)
            ->count();

        $exemptionCount = ExemptableEntityQuery::registered(OwnerUiScope::apply(TaxExemption::query(), includeGlobal: false))
            ->active()
            ->count();

        return [
            'zones' => $zoneCount,
            'rates' => $rateCount,
            'classes' => $classCount,
            'exemptions' => $exemptionCount,
        ];
    }
}
