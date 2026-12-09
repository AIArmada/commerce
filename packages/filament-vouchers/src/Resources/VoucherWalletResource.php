<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Resources;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentVouchers\Resources\VoucherWalletResource\Pages\ListVoucherWallets;
use AIArmada\FilamentVouchers\Resources\VoucherWalletResource\Tables\VoucherWalletsTable;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use AIArmada\Vouchers\Features\Wallet\Api\WalletApi;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class VoucherWalletResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(WalletApi::class)->walletModelClass()());
    }

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedWallet;

    protected static ?string $navigationLabel = 'Voucher Wallets';

    protected static ?string $modelLabel = 'Wallet Entry';

    protected static ?string $pluralModelLabel = 'Wallet Entries';

    public static function canViewAny(): bool
    {
        return FilamentPermission::hasAbility('voucher.viewAny');
    }

    public static function canView(Model $record): bool
    {
        return FilamentPermission::hasAbility('voucher.view');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::canViewAny();
    }

    public static function table(Table $table): Table
    {
        return VoucherWalletsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVoucherWallets::route('/'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        $count = (int) OwnerCache::remember(
            OwnerContext::resolve(),
            'filament-vouchers.nav-badge.wallet-entries',
            30,
            static fn (): int => (int) self::getEloquentQuery()->whereNotNull('claimed_at')
                ->whereNull('redeemed_at')
                ->count(),
        );

        return $count > 0 ? (string) $count : null;
    }

    /**
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Model> $query */
        $query = parent::getEloquentQuery();

        if (! OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            return $query;
        }

        $config = OwnerScopeConfigFactory::forModelClass(static::getModel());
        $owner = OwnerContext::resolveConfigured($config);
        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            sprintf('%s requires an owner context or explicit global context.', static::getModel()),
        );

        return OwnerQuery::applyToEloquentBuilder(
            $query->withoutGlobalScope(OwnerScope::class),
            $owner,
            false,
            $config->ownerTypeColumn,
            $config->ownerIdColumn,
        )->whereIn('voucher_id', app(LifecycleApi::class)->visibleVoucherIds());
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'info';
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-vouchers.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-vouchers.resources.navigation_sort.voucher_wallets', 30);
    }
}
