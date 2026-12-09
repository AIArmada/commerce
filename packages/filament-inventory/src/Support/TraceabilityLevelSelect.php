<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Support;

use AIArmada\Inventory\Features\Stock\Api\StockApi;
use Filament\Forms\Components\Select;

final class TraceabilityLevelSelect
{
    public static function make(): Select
    {
        return Select::make('inventory_level_id')
            ->label('Inventory item and location')
            ->visibleOn('create')
            ->required(fn (string $operation): bool => $operation === 'create')
            ->dehydrated(fn (string $operation): bool => $operation === 'create')
            ->searchable()
            ->getSearchResultsUsing(fn (string $search): array => app(StockApi::class)->searchLevels($search))
            ->getOptionLabelUsing(fn ($value): ?string => is_scalar($value) ? app(StockApi::class)->levelLabelForMutation((string) $value) : null);
    }
}
