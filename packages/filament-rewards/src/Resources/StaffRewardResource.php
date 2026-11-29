<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources;

use AIArmada\FilamentRewards\Support\RewardAdminLookupCache;
use AIArmada\FilamentRewards\Support\RewardAdminPresenter;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Model;
use Override;

abstract class StaffRewardResource extends Resource
{
    #[Override]
    public static function canCreate(): bool
    {
        return false;
    }

    #[Override]
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    #[Override]
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    #[Override]
    public static function canDeleteAny(): bool
    {
        return false;
    }

    #[Override]
    public static function canForceDelete(Model $record): bool
    {
        return false;
    }

    #[Override]
    public static function canForceDeleteAny(): bool
    {
        return false;
    }

    #[Override]
    public static function canRestore(Model $record): bool
    {
        return false;
    }

    #[Override]
    public static function canRestoreAny(): bool
    {
        return false;
    }

    #[Override]
    public static function canReorder(): bool
    {
        return false;
    }

    #[Override]
    public static function canReplicate(Model $record): bool
    {
        return false;
    }

    #[Override]
    public static function canViewAny(): bool
    {
        return RewardAdminPresenter::staffActor() !== null && parent::canViewAny();
    }

    #[Override]
    public static function canView(Model $record): bool
    {
        return RewardAdminPresenter::staffActor() !== null
            && is_a($record, static::getModel())
            && $record->exists
            && app(RewardAdminLookupCache::class)->recordVisible(
                static::getModel(),
                (string) $record->getKey(),
                static fn (): bool => static::getEloquentQuery()->whereKey($record->getKey())->exists(),
            )
            && parent::canView($record);
    }
}
