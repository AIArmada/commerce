<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Resources;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentVouchers\Resources\VoucherUsageResource\Pages\ListVoucherUsages;
use AIArmada\FilamentVouchers\Resources\VoucherUsageResource\Tables\VoucherUsagesTable;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

final class VoucherUsageResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(LifecycleApi::class)->voucherUsageModelClass()());
    }

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?string $navigationLabel = 'Voucher Usage';

    protected static ?string $recordTitleAttribute = 'user_identifier';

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
        return VoucherUsagesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVoucherUsages::route('/'),
        ];
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['id'];
    }

    /**
     * Voucher usages do not have owner columns; scope via the related voucher.
     *
     * @return Builder<Model>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Model> $query */
        $query = parent::getEloquentQuery();

        if (! OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            return $query;
        }

        return $query->whereIn('voucher_id', app(LifecycleApi::class)->visibleVoucherIds());
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-vouchers.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-vouchers.resources.navigation_sort.voucher_usage', 45);
    }
}
