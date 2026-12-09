<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardFundingResource;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentRewards\Queries\RewardProgramScopeQuery;
use AIArmada\FilamentRewards\Resources\RewardFundingResource\Pages\ListRewardFunding;
use AIArmada\FilamentRewards\Resources\RewardFundingResource\Tables\RewardFundingTable;
use AIArmada\FilamentRewards\Resources\StaffRewardResource;
use AIArmada\Rewards\Features\Finance\Api\RewardFinanceAdminApi;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;
use UnitEnum;

class RewardFundingResource extends StaffRewardResource
{
    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-rewards.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-rewards.navigation.sort.funding');
    }

    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(RewardFinanceAdminApi::class)->fundingEntryModelClass()());
    }

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $navigationLabel = 'Funding';

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return RewardProgramScopeQuery::withBudgetBalances(
            RewardProgramScopeQuery::applyProgramColumn(parent::getEloquentQuery())
        );
    }

    public static function table(Table $table): Table
    {
        return RewardFundingTable::configure($table);
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListRewardFunding::route('/'),
        ];
    }
}
