<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardAppealResource;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentRewards\Queries\RewardProgramScopeQuery;
use AIArmada\FilamentRewards\Resources\RewardAppealResource\Pages\ListRewardAppeals;
use AIArmada\FilamentRewards\Resources\RewardAppealResource\Pages\ViewRewardAppeal;
use AIArmada\FilamentRewards\Resources\RewardAppealResource\Schemas\RewardAppealInfolist;
use AIArmada\FilamentRewards\Resources\RewardAppealResource\Tables\RewardAppealsTable;
use AIArmada\FilamentRewards\Resources\StaffRewardResource;
use AIArmada\Rewards\Features\Entitlements\Api\RewardAwardAdminApi;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;
use UnitEnum;

class RewardAppealResource extends StaffRewardResource
{
    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-rewards.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-rewards.navigation.sort.appeals');
    }

    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(RewardAwardAdminApi::class)->appealModelClass()());
    }

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    #[Override]
    public static function infolist(Schema $schema): Schema
    {
        return RewardAppealInfolist::configure($schema);
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return RewardProgramScopeQuery::applyViaAward(parent::getEloquentQuery()->with('award'));
    }

    public static function table(Table $table): Table
    {
        return RewardAppealsTable::configure($table);
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListRewardAppeals::route('/'),
            'view' => ViewRewardAppeal::route('/{record}'),
        ];
    }
}
