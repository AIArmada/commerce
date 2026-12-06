<?php

declare(strict_types=1);

namespace AIArmada\FilamentInventory\Support;

use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Support\InventoryOwnerScope;
use Filament\Forms\Components\Select;
use Illuminate\Database\Eloquent\Builder;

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
            ->getSearchResultsUsing(fn (string $search): array => self::query()
                ->where(function (Builder $query) use ($search): void {
                    self::searchInventoryableId($query, $search);

                    $pattern = LikeSearch::contains($search);
                    LikeSearch::orWhereLike($query, 'inventoryable_type', $pattern);
                    $query->orWhereHas('location', fn (Builder $location) => LikeSearch::whereLike($location, 'name', $pattern));
                })
                ->orderBy('id')
                ->limit(50)
                ->get()
                ->mapWithKeys(fn (InventoryLevel $level): array => [$level->id => self::label($level)])
                ->all())
            ->getOptionLabelUsing(function ($value): ?string {
                $level = self::query()->whereKey($value)->first();

                return $level === null ? null : self::label($level);
            });
    }

    /** @return Builder<InventoryLevel> */
    private static function query(): Builder
    {
        return InventoryOwnerScope::forMutation(InventoryLevel::query())
            ->whereHas('location', fn (Builder $query): Builder => InventoryOwnerScope::forMutation($query))
            ->with('location');
    }

    /** @param Builder<InventoryLevel> $query */
    private static function searchInventoryableId(Builder $query, string $search): void
    {
        $query->whereRaw(
            'CAST(inventoryable_id AS TEXT) ILIKE ? ' . LikeSearch::escapeClause(),
            [LikeSearch::contains($search)],
        );
    }

    private static function label(InventoryLevel $level): string
    {
        return class_basename($level->inventoryable_type) . ' ' . $level->inventoryable_id . ' — ' . $level->location->name;
    }
}
