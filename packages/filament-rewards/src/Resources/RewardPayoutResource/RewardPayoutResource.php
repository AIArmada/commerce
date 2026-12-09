<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardPayoutResource;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentRewards\Queries\RewardProgramScopeQuery;
use AIArmada\FilamentRewards\Resources\RewardPayoutResource\Pages\ListRewardPayouts;
use AIArmada\FilamentRewards\Resources\RewardPayoutResource\Tables\RewardPayoutsTable;
use AIArmada\FilamentRewards\Resources\StaffRewardResource;
use AIArmada\Rewards\Features\Finance\Api\RewardFinanceAdminApi;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;
use UnitEnum;

class RewardPayoutResource extends StaffRewardResource
{
    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-rewards.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-rewards.navigation.sort.payouts');
    }

    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(RewardFinanceAdminApi::class)->payoutRequestModelClass()());
    }

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedCurrencyDollar;

    protected static ?string $navigationLabel = 'Payouts';

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return RewardProgramScopeQuery::applyProgramColumn(parent::getEloquentQuery());
    }

    public static function table(Table $table): Table
    {
        return RewardPayoutsTable::configure($table);
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListRewardPayouts::route('/'),
        ];
    }
}
