<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferrals\Resources\ReferralRewardResource;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\FilamentReferrals\Persistence\ReferralFilamentScope;
use AIArmada\FilamentReferrals\Resources\ReferralRewardResource\Pages\ListReferralRewards;
use AIArmada\FilamentReferrals\Resources\ReferralRewardResource\Pages\ViewReferralReward;
use AIArmada\FilamentReferrals\Resources\ReferralRewardResource\Schemas\ReferralRewardInfolist;
use AIArmada\FilamentReferrals\Resources\ReferralRewardResource\Tables\ReferralRewardsTable;
use AIArmada\Referrals\Models\ReferralReward;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;
use UnitEnum;

class ReferralRewardResource extends Resource
{
    protected static ?string $model = ReferralReward::class;

    public static function canViewAny(): bool
    {
        return FilamentPermission::hasAbility('referral-reward.viewAny') && parent::canViewAny();
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof ReferralReward && FilamentPermission::hasAbility('referral-reward.view') && parent::canView($record) && static::getEloquentQuery()->whereKey($record->getKey())->exists();
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof ReferralReward && FilamentPermission::hasAbility('referral-reward.update') && parent::canEdit($record) && static::getEloquentQuery()->whereKey($record->getKey())->exists();
    }

    public static function canDelete(Model $record): bool
    {
        return $record instanceof ReferralReward && FilamentPermission::hasAbility('referral-reward.delete') && parent::canDelete($record) && static::getEloquentQuery()->whereKey($record->getKey())->exists();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-referrals.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-referrals.navigation.sort.rewards');
    }

    #[Override]
    public static function infolist(Schema $schema): Schema
    {
        return ReferralRewardInfolist::configure($schema);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return ReferralRewardsTable::configure($table);
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return ReferralFilamentScope::applyProgramColumn(
            parent::getEloquentQuery()->with(['program', 'invite', 'beneficiary']),
        );
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListReferralRewards::route('/'),
            'view' => ViewReferralReward::route('/{record}'),
        ];
    }
}
