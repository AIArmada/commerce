<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashierChip\Resources;

use AIArmada\CashierChip\Billing\CustomerOwnerResolver;
use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

abstract class BaseCashierChipResource extends Resource
{
    protected static ?string $tenantOwnershipRelationshipName = 'owner';

    abstract protected static function navigationSortKey(): string;

    public static function canViewAny(): bool
    {
        return static::hasBillingPermission('view') && parent::canViewAny();
    }

    public static function canView(Model $record): bool
    {
        return static::hasBillingPermission('view')
            && static::getEloquentQuery()->whereKey($record->getKey())->exists()
            && parent::canView($record);
    }

    public static function canCreate(): bool
    {
        return static::hasBillingPermission('create') && parent::canCreate();
    }

    public static function canEdit(Model $record): bool
    {
        return static::hasBillingPermission('update')
            && static::getEloquentQuery()->whereKey($record->getKey())->exists()
            && parent::canEdit($record);
    }

    public static function canDelete(Model $record): bool
    {
        return static::hasBillingPermission('delete')
            && static::getEloquentQuery()->whereKey($record->getKey())->exists()
            && parent::canDelete($record);
    }

    protected static function hasBillingPermission(string $action): bool
    {
        return (! OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled || OwnerContext::resolve() !== null)
            && FilamentPermission::hasAbility('cashier-chip.' . static::navigationSortKey() . '.' . $action);
    }

    final public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-cashier-chip.navigation.group');
    }

    final public static function getNavigationSort(): ?int
    {
        return config('filament-cashier-chip.resources.navigation_sort.' . static::navigationSortKey());
    }

    final public static function getNavigationBadge(): ?string
    {
        try {
            $count = OwnerCache::remember(
                OwnerContext::resolve(),
                'filament-cashier-chip.badge.' . static::navigationSortKey(),
                (int) config('filament-cashier-chip.navigation.badge_cache_ttl', 30),
                fn (): int => static::getEloquentQuery()->count(),
            );
        } catch (NoCurrentOwnerException) {
            return null;
        }

        return $count > 0 ? (string) $count : null;
    }

    final public static function getNavigationBadgeColor(): ?string
    {
        return config('filament-cashier-chip.navigation.badge_color', 'success');
    }

    /**
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        if (! OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled) {
            return $query;
        }

        $model = $query->getModel();

        if ($model === null) {
            return $query->whereRaw('1 = 0');
        }

        $owner = OwnerContext::resolve();

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            sprintf('%s requires an owner context or explicit global context.', static::class),
        );

        if (! method_exists($model, 'ownerScopeConfig')) {
            return static::customerOwnerResolver()->scopeQuery($query, $owner);
        }

        $config = $model->ownerScopeConfig();

        $query->withoutGlobalScope(OwnerScope::class);

        return OwnerQuery::applyToEloquentBuilder(
            $query,
            $owner,
            false,
            $config->ownerTypeColumn,
            $config->ownerIdColumn,
        );
    }

    public static function customerOwnerResolver(): CustomerOwnerResolver
    {
        return app(CustomerOwnerResolver::class);
    }

    protected static function pollingInterval(): string
    {
        return (string) config('filament-cashier-chip.tables.polling_interval', '45s');
    }

    protected static function formatAmount(int $amount, ?string $currency = null): string
    {
        $currency = $currency ?? config('cashier-chip.currency', 'MYR');

        return MoneyFormatter::formatMinorWithCode($amount, $currency);
    }
}
