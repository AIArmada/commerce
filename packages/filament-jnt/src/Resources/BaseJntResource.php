<?php

declare(strict_types=1);

namespace AIArmada\FilamentJnt\Resources;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

abstract class BaseJntResource extends Resource
{
    protected static ?string $tenantOwnershipRelationshipName = 'owner';

    abstract protected static function navigationSortKey(): string;

    final public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-jnt.navigation.group');
    }

    final public static function getNavigationSort(): ?int
    {
        return config('filament-jnt.resources.navigation_sort.' . static::navigationSortKey());
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (Filament::auth()?->user() !== null) && parent::shouldRegisterNavigation();
    }

    final public static function getNavigationBadge(): ?string
    {
        if (Filament::auth()?->user() === null) {
            return null;
        }

        $query = static::getEloquentQuery()->toBase();
        $count = OwnerCache::rememberQueryCount(
            OwnerUiScope::resolveOwner(static::getModel(), static::ownerScopeConfigKey()),
            'filament-jnt.nav-badge.' . static::navigationSortKey(),
            30,
            $query,
        );

        return $count > 0 ? (string) $count : null;
    }

    final public static function getNavigationBadgeColor(): ?string
    {
        return config('filament-jnt.navigation.badge_color', 'primary');
    }

    protected static function pollingInterval(): string
    {
        return (string) config('filament-jnt.polling_interval', '30s');
    }

    protected static function ownerScopeConfigKey(): ?string
    {
        return null;
    }

    /**
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        $includeGlobal = OwnerScopeConfigFactory::fromConfig('jnt.owner')->includeGlobal;

        return OwnerUiScope::apply(
            parent::getEloquentQuery(),
            configKey: static::ownerScopeConfigKey(),
            includeGlobal: $includeGlobal,
        );
    }
}
