<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Widgets;

use AIArmada\Cart\Features\Snapshots\Models\CartSnapshot as Cart;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRecordOwnerContext;
use AIArmada\FilamentVouchers\Resources\VoucherResource;
use AIArmada\FilamentVouchers\Support\CartSnapshotAccess;
use AIArmada\FilamentVouchers\Support\VoucherCartConditionQuery;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * Widget showing cart usage statistics for a voucher
 */
#[Lazy]
final class VoucherCartStatsWidget extends BaseWidget
{
    public static function canView(): bool
    {
        return VoucherResource::canViewAny();
    }

    use VerifiesRecordOwnerContext;

    #[Locked]
    public ?Model $record = null;

    protected function getStats(): array
    {
        if (! $this->record instanceof Voucher) {
            return [];
        }

        $stats = [];

        // Active carts count (if filament-cart is available)
        if (class_exists(Cart::class)) {
            $activeCarts = $this->getActiveCartsCount();

            $stats[] = Stat::make('Active Carts', $activeCarts)
                ->description('Carts with this voucher currently applied')
                ->descriptionIcon(Heroicon::OutlinedShoppingCart)
                ->color($activeCarts > 0 ? 'success' : 'gray');
        }

        // Total redemptions
        $totalRedemptions = $this->record->usages()->count();
        $stats[] = Stat::make('Total Redemptions', $totalRedemptions)
            ->description('Number of times this voucher has been used')
            ->descriptionIcon(Heroicon::OutlinedCheckCircle)
            ->color($totalRedemptions > 0 ? 'info' : 'gray');

        // Remaining uses (if usage limit is set)
        if ($this->record->usage_limit !== null) {
            $remaining = max(0, $this->record->usage_limit - $totalRedemptions);
            $stats[] = Stat::make('Remaining Uses', $remaining)
                ->description('Available redemptions left')
                ->descriptionIcon(Heroicon::OutlinedTicket)
                ->color($remaining > 0 ? 'success' : 'danger');
        }

        return $stats;
    }

    /**
     * Get count of active carts using this voucher
     */
    protected function getActiveCartsCount(): int
    {
        if (! $this->record instanceof Voucher) {
            return 0;
        }

        try {
            /** @var Voucher $voucher */
            $voucher = $this->record;

            /** @var class-string<Cart> $cartModel */
            $cartModel = Cart::class;

            $cartQuery = VoucherCartConditionQuery::apply(
                CartSnapshotAccess::scope($cartModel::query()),
                $voucher->code,
            );

            return $cartQuery->count();
        } catch (Throwable $exception) {
            return 0;
        }
    }
}
