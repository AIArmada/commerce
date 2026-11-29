<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardPayeeResource;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentRewards\Queries\RewardProgramScopeQuery;
use AIArmada\FilamentRewards\Resources\RewardPayeeResource\Pages\ListRewardPayees;
use AIArmada\FilamentRewards\Resources\RewardPayeeResource\Tables\RewardPayeesTable;
use AIArmada\FilamentRewards\Resources\StaffRewardResource;
use AIArmada\Rewards\Features\Finance\Models\RewardPayee;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Override;
use UnitEnum;

class RewardPayeeResource extends StaffRewardResource
{
    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-rewards.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-rewards.navigation.sort.payees');
    }

    protected static ?string $model = RewardPayee::class;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static ?string $navigationLabel = 'Payees';

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        $config = RewardPayee::ownerScopeConfig();

        $query = $config->enabled
            ? RewardPayee::query()->forOwner(OwnerContext::resolveConfigured($config), $config->includeGlobal)
            : RewardPayee::query();

        return RewardProgramScopeQuery::withRecipientLabel(
            $query,
            $query->getModel()->qualifyColumn('recipient_type'),
            $query->getModel()->qualifyColumn('recipient_id'),
        );
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return RewardPayeesTable::configure($table);
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListRewardPayees::route('/'),
        ];
    }
}
