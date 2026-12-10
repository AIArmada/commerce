<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashierChip\Resources;

use AIArmada\Chip\Features\Collect\Api\PurchaseAnalytics;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentCashierChip\Resources\InvoiceResource\Pages\ListInvoices;
use AIArmada\FilamentCashierChip\Resources\InvoiceResource\Pages\ViewInvoice;
use AIArmada\FilamentCashierChip\Resources\InvoiceResource\Schemas\InvoiceInfolist;
use AIArmada\FilamentCashierChip\Resources\InvoiceResource\Tables\InvoiceTable;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Override;

final class InvoiceResource extends BaseCashierChipResource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(PurchaseAnalytics::class)->purchaseModelClass());
    }

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?string $recordTitleAttribute = 'reference';

    public static function getModelLabel(): string
    {
        return __('filament-cashier-chip::filament-cashier-chip.invoice.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('filament-cashier-chip::filament-cashier-chip.invoice.plural');
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return InvoiceTable::configure($table);
    }

    #[Override]
    public static function infolist(Schema $schema): Schema
    {
        return InvoiceInfolist::configure($schema);
    }

    public static function getGloballySearchableAttributes(): array
    {
        return [
            'reference',
            'reference_generated',
            'client->email',
            'client->full_name',
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInvoices::route('/'),
            'view' => ViewInvoice::route('/{record}'),
        ];
    }

    protected static function navigationSortKey(): string
    {
        return 'invoices';
    }
}
