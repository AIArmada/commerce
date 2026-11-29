<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardFraudResource;

use AIArmada\FilamentRewards\Queries\RewardProgramScopeQuery;
use AIArmada\FilamentRewards\Resources\RewardFraudResource\Pages\ListRewardFraudCases;
use AIArmada\FilamentRewards\Resources\RewardFraudResource\Tables\RewardFraudTable;
use AIArmada\FilamentRewards\Resources\StaffRewardResource;
use AIArmada\FilamentRewards\Support\RewardAdminPresenter;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;
use UnitEnum;

class RewardFraudResource extends StaffRewardResource
{
    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-rewards.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-rewards.navigation.sort.fraud');
    }

    protected static ?string $model = RewardAward::class;

    protected static ?string $slug = 'reward-fraud-stewardship';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedShieldExclamation;

    protected static ?string $navigationLabel = 'Fraud stewardship';

    #[Override]
    public static function canViewAny(): bool
    {
        return RewardAdminPresenter::canStewardFraud() && parent::canViewAny();
    }

    #[Override]
    public static function canView(Model $record): bool
    {
        return RewardAdminPresenter::canStewardFraud() && parent::canView($record);
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        $query = RewardProgramScopeQuery::applyProgramColumn(parent::getEloquentQuery())
            ->whereIn('status', ['held', 'pending_review'])
            ->orderByDesc('decided_at');

        return RewardProgramScopeQuery::withRecipientLabel(
            $query,
            $query->getModel()->qualifyColumn('recipient_type'),
            $query->getModel()->qualifyColumn('recipient_id'),
        );
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return RewardFraudTable::configure($table);
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListRewardFraudCases::route('/'),
        ];
    }
}
