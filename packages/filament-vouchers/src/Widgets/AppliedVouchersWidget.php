<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Widgets;

use AIArmada\Cart\Runtime\CartInstanceManager;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRecordOwnerContext;
use AIArmada\FilamentVouchers\Resources\VoucherResource;
use AIArmada\FilamentVouchers\Support\CartSnapshotAccess;
use AIArmada\FilamentVouchers\Support\MoneyHelper;
use AIArmada\Vouchers\Conditions\VoucherCondition;
use AIArmada\Vouchers\Features\CartIntegration\Api\CartVoucherConditions;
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
            ->query(fn () => $this->getAppliedVouchersQuery())
            ->columns([
                TextColumn::make('code')
                    ->label('Voucher Code')
                    ->icon(Heroicon::OutlinedTicket)
                    ->copyable()
                    ->searchable()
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
                    ->formatStateUsing(function (array $state): string {
                        $type = $state['type'] ?? 'fixed';
                        $value = $state['value'] ?? 0;
                        $currency = $state['currency'] ?? 'MYR';

                        return match ($type) {
                            'percentage' => number_format($value / 100, 2) . ' %',
                            'fixed' => MoneyHelper::formatMoney((int) $value, (string) $currency),
                            'free_shipping' => 'Free Shipping',
                            default => 'N/A',
                        };
                    })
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

    protected function getAppliedVouchersQuery(): mixed
    {
        $record = $this->record;
        $snapshotClass = CartSnapshotAccess::snapshotModelClass();

        if (! $record instanceof $snapshotClass) {
            return collect([]);
        }

        if (! CartSnapshotAccess::allows($record)) {
            return collect([]);
        }

        try {
            $cartInstance = app(CartInstanceManager::class)->resolveForSnapshot(CartSnapshotAccess::snapshotData($record));

            $appliedVouchers = [];

            foreach (app(CartVoucherConditions::class)->forCart($cartInstance) as $condition) {
                if ($condition instanceof VoucherCondition) {
                    $appliedVouchers[] = $condition->getVoucher();
                }
            }

            /** @var Collection<int|string, mixed> $voucherCollection */
            $voucherCollection = collect($appliedVouchers);

            return $voucherCollection->map(function ($voucher) {
                return [
                    'code' => $voucher->code ?? 'N/A',
                    'type' => $voucher->type->value ?? 'unknown',
                    'discount' => [
                        'type' => $voucher->type->value ?? 'fixed',
                        'value' => $voucher->value ?? 0,
                        'currency' => $voucher->currency ?? 'MYR',
                    ],
                    'description' => $voucher->description ?? '',
                ];
            });
        } catch (Throwable $exception) {
            return collect([]);
        }
    }
}
