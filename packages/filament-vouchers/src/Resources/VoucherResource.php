<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Resources;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentVouchers\Resources\VoucherResource\Pages\CreateVoucher;
use AIArmada\FilamentVouchers\Resources\VoucherResource\Pages\EditVoucher;
use AIArmada\FilamentVouchers\Resources\VoucherResource\Pages\ListVouchers;
use AIArmada\FilamentVouchers\Resources\VoucherResource\Pages\ViewVoucher;
use AIArmada\FilamentVouchers\Resources\VoucherResource\RelationManagers\VoucherUsagesRelationManager;
use AIArmada\FilamentVouchers\Resources\VoucherResource\RelationManagers\WalletEntriesRelationManager;
use AIArmada\FilamentVouchers\Resources\VoucherResource\Schemas\VoucherForm;
use AIArmada\FilamentVouchers\Resources\VoucherResource\Schemas\VoucherInfolist;
use AIArmada\FilamentVouchers\Resources\VoucherResource\Tables\VouchersTable;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class VoucherResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(LifecycleApi::class)->voucherModelClass()());
    }

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedTicket;

    protected static ?string $recordTitleAttribute = 'code';

    protected static ?string $navigationLabel = 'Vouchers';

    protected static ?string $modelLabel = 'Voucher';

    protected static ?string $pluralModelLabel = 'Vouchers';

    public static function form(Schema $schema): Schema
    {
        return VoucherForm::configure($schema);
    }

    public static function canViewAny(): bool
    {
        return FilamentPermission::hasAbility('voucher.viewAny');
    }

    public static function canView(Model $record): bool
    {
        return FilamentPermission::hasAbility('voucher.view');
    }

    public static function canCreate(): bool
    {
        return FilamentPermission::hasAbility('voucher.create');
    }

    public static function canEdit(Model $record): bool
    {
        return FilamentPermission::hasAbility('voucher.update');
    }

    public static function canDelete(Model $record): bool
    {
        return FilamentPermission::hasAbility('voucher.delete');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function infolist(Schema $schema): Schema
    {
        return VoucherInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return VouchersTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            VoucherUsagesRelationManager::class,
            WalletEntriesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVouchers::route('/'),
            'create' => CreateVoucher::route('/create'),
            'view' => ViewVoucher::route('/{record}'),
            'edit' => EditVoucher::route('/{record}/edit'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        $count = (int) OwnerCache::remember(
            OwnerContext::resolve(),
            'filament-vouchers.nav-badge.vouchers',
            30,
            static fn (): int => (int) self::getEloquentQuery()->count(),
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

        if (OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            $owner = OwnerContext::resolve();

            /** @var Builder<Model> $scoped */
            $scoped = OwnerQuery::applyToEloquentBuilder(
                $query,
                $owner,
                OwnerScopeConfigFactory::fromConfig('vouchers.owner')->includeGlobal,
            );

            return $scoped;
        }

        return $query;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'primary';
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-vouchers.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-vouchers.resources.navigation_sort.vouchers', 10);
    }
}
