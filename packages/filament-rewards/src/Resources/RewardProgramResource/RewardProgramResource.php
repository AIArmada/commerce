<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardProgramResource;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentRewards\Resources\RewardProgramResource\Pages\CreateRewardProgram;
use AIArmada\FilamentRewards\Resources\RewardProgramResource\Pages\ListRewardPrograms;
use AIArmada\FilamentRewards\Resources\RewardProgramResource\Pages\ViewRewardProgram;
use AIArmada\FilamentRewards\Resources\RewardProgramResource\Schemas\RewardProgramForm;
use AIArmada\FilamentRewards\Resources\RewardProgramResource\Schemas\RewardProgramInfolist;
use AIArmada\FilamentRewards\Resources\RewardProgramResource\Tables\RewardProgramsTable;
use AIArmada\FilamentRewards\Resources\StaffRewardResource;
use AIArmada\FilamentRewards\Support\RewardAdminPresenter;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramAdminApi;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Override;
use UnitEnum;

class RewardProgramResource extends StaffRewardResource
{
    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-rewards.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-rewards.navigation.sort.programs');
    }

    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(RewardProgramAdminApi::class)->programModelClass()());
    }

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedGift;

    protected static ?string $recordTitleAttribute = 'title';

    #[Override]
    public static function canCreate(): bool
    {
        return RewardAdminPresenter::staffActor() !== null;
    }

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return RewardProgramForm::configure($schema);
    }

    #[Override]
    public static function infolist(Schema $schema): Schema
    {
        return RewardProgramInfolist::configure($schema);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return RewardProgramsTable::configure($table);
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListRewardPrograms::route('/'),
            'create' => CreateRewardProgram::route('/create'),
            'view' => ViewRewardProgram::route('/{record}'),
        ];
    }
}
