<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Widgets;

use AIArmada\Cart\Features\Snapshots\Models\CartSnapshot as Cart;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRecordOwnerContext;
use AIArmada\FilamentVouchers\Resources\VoucherResource;
use AIArmada\FilamentVouchers\Support\CartSnapshotAccess;
use AIArmada\FilamentVouchers\Support\VoucherCartConditionQuery;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Locked;
use Throwable;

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
        if (! $this->isVoucherRecord()) {
            return [];
        }

        $stats = [];

        if (class_exists(Cart::class)) {
            $activeCarts = $this->getActiveCartsCount();

            $stats[] = Stat::make('Active Carts', $activeCarts)
                ->description('Carts with this voucher currently applied')
                ->descriptionIcon(Heroicon::OutlinedShoppingCart)
                ->color($activeCarts > 0 ? 'success' : 'gray');
        }

        $totalRedemptions = app(LifecycleApi::class)->usageCount((string) $this->record->getKey());
        $stats[] = Stat::make('Total Redemptions', $totalRedemptions)
            ->description('Number of times this voucher has been used')
            ->descriptionIcon(Heroicon::OutlinedCheckCircle)
            ->color($totalRedemptions > 0 ? 'info' : 'gray');

        if ($this->record->getAttribute('usage_limit') !== null) {
            $remaining = max(0, (int) $this->record->getAttribute('usage_limit') - $totalRedemptions);
            $stats[] = Stat::make('Remaining Uses', $remaining)
                ->description('Available redemptions left')
                ->descriptionIcon(Heroicon::OutlinedTicket)
                ->color($remaining > 0 ? 'success' : 'danger');
        }

        return $stats;
    }

    protected function getActiveCartsCount(): int
    {
        if (! $this->isVoucherRecord()) {
            return 0;
        }

        try {
            /** @var class-string<Cart> $cartModel */
            $cartModel = Cart::class;

            $cartQuery = VoucherCartConditionQuery::apply(
                CartSnapshotAccess::scope($cartModel::query()),
                (string) $this->record->getAttribute('code'),
            );

            return $cartQuery->count();
        } catch (Throwable) {
            return 0;
        }
    }

    private function isVoucherRecord(): bool
    {
        $voucherClass = app(LifecycleApi::class)->voucherModelClass();

        return $this->record instanceof $voucherClass;
    }
}
