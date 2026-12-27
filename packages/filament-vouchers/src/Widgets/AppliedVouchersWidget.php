<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Widgets;

use AIArmada\Cart\Features\Snapshots\Models\CartSnapshot as Cart;
use AIArmada\Cart\Runtime\CartInstanceManager;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRecordOwnerContext;
use AIArmada\FilamentVouchers\Resources\VoucherResource;
use AIArmada\FilamentVouchers\Support\CartSnapshotAccess;
use AIArmada\FilamentVouchers\Support\MoneyHelper;
use AIArmada\Vouchers\Conditions\VoucherCondition;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Features\CartIntegration\EntryPoints\CartWithVouchers;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Throwable;

final class AppliedVouchersWidget extends BaseWidget
{
    public static function canView(): bool
    {
        return VoucherResource::canViewAny();
    }

    use VerifiesRecordOwnerContext;

    #[Locked]
    public ?Model $record = null;

    protected int | string | array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): Collection => $this->getAppliedVouchersQuery())
            ->columns([
                TextColumn::make('code')
                    ->label('Voucher Code')
                    ->icon(Heroicon::OutlinedTicket)
                    ->copyable()
                    ->weight('bold'),

                TextColumn::make('type')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'percentage' => 'Percentage',
                        'fixed' => 'Fixed Amount',
                        'free_shipping' => 'Free Shipping',
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'percentage' => 'success',
                        'fixed' => 'info',
                        'free_shipping' => 'warning',
                        default => 'gray',
                    }),

                TextColumn::make('discount')
                    ->label('Discount')
                    ->weight('semibold'),

                TextColumn::make('description')
                    ->label('Description')
                    ->wrap()
                    ->limit(50)
                    ->toggleable(),
            ])
            ->emptyStateHeading('No Vouchers Applied')
            ->emptyStateDescription('This cart does not have any vouchers applied yet.')
            ->emptyStateIcon(Heroicon::OutlinedTicket)
            ->actions([
            ]);
    }

    protected function getTableHeading(): string
    {
        return 'Applied Vouchers';
    }

    protected function getTableDescription(): string
    {
        return 'Vouchers currently applied to this cart';
    }

    /**
     * Get query builder for applied vouchers
     */
    protected function getAppliedVouchersQuery(): mixed
    {
        if (! $this->record instanceof Cart) {
            return collect([]);
        }

        if (! CartSnapshotAccess::allows($this->record)) {
            return collect([]);
        }

        try {
            $cartInstance = app(CartInstanceManager::class)->resolveForSnapshot($this->record->toSnapshotData());

            $conditions = (new CartWithVouchers($cartInstance))->getAppliedVouchers();

            return collect($conditions)->map(static function (VoucherCondition $condition): array {
                $voucher = $condition->getVoucher();

                return [
                    'code' => $voucher->code,
                    'type' => $voucher->type->value,
                    'discount' => match ($voucher->type) {
                        VoucherType::Percentage => $voucher->getFormattedValue(),
                        VoucherType::Fixed => MoneyHelper::formatMoney($voucher->value, $voucher->currency),
                        VoucherType::FreeShipping => 'Free Shipping',
                        default => 'N/A',
                    },
                    'description' => $voucher->description ?? '',
                ];
            });
        } catch (Throwable $exception) {
            return collect([]);
        }
    }
}
