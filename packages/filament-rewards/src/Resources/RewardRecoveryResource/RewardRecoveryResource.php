<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardRecoveryResource;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentRewards\Queries\RewardProgramScopeQuery;
use AIArmada\FilamentRewards\Resources\RewardRecoveryResource\Pages\ListRewardRecoveries;
use AIArmada\FilamentRewards\Resources\RewardRecoveryResource\Tables\RewardRecoveriesTable;
use AIArmada\FilamentRewards\Resources\StaffRewardResource;
use AIArmada\Rewards\Features\Entitlements\Api\RewardAwardAdminApi;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;
use UnitEnum;

class RewardRecoveryResource extends StaffRewardResource
{
    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-rewards.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-rewards.navigation.sort.recoveries');
    }

    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(RewardAwardAdminApi::class)->recoveryModelClass()());
    }

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedScale;

    protected static ?string $navigationLabel = 'Recoveries';

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return RewardProgramScopeQuery::applyViaAward(parent::getEloquentQuery());
    }

    public static function table(Table $table): Table
    {
        return RewardRecoveriesTable::configure($table);
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListRewardRecoveries::route('/'),
        ];
    }
}
