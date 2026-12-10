<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Widgets;

use AIArmada\Cart\Features\Snapshots\Api\SnapshotsApi;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRecordOwnerContext;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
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
        $record = $this->voucherRecord();

        if ($record === null) {
            return [];
        }

        $stats = [];

        if ($this->snapshotModelClass() !== null) {
            $activeCarts = $this->getActiveCartsCount();

            $stats[] = Stat::make('Active Carts', $activeCarts)
                ->description('Carts with this voucher currently applied')
                ->descriptionIcon(Heroicon::OutlinedShoppingCart)
                ->color($activeCarts > 0 ? 'success' : 'gray');
        }

        $totalRedemptions = app(LifecycleApi::class)->usageCount((string) $record->getKey());
        $stats[] = Stat::make('Total Redemptions', $totalRedemptions)
            ->description('Number of times this voucher has been used')
            ->descriptionIcon(Heroicon::OutlinedCheckCircle)
            ->color($totalRedemptions > 0 ? 'info' : 'gray');

        if ($record->getAttribute('usage_limit') !== null) {
            $remaining = max(0, (int) $record->getAttribute('usage_limit') - $totalRedemptions);
            $stats[] = Stat::make('Remaining Uses', $remaining)
                ->description('Available redemptions left')
                ->descriptionIcon(Heroicon::OutlinedTicket)
                ->color($remaining > 0 ? 'success' : 'danger');
        }

        return $stats;
    }

    protected function getActiveCartsCount(): int
    {
        $record = $this->voucherRecord();

        if ($record === null) {
            return 0;
        }

        try {
            $cartModel = $this->snapshotModelClass();

            if ($cartModel === null) {
                return 0;
            }

            $cartQuery = VoucherCartConditionQuery::apply(
                CartSnapshotAccess::scope($cartModel::query()),
                (string) $record->getAttribute('code'),
            );

            return $cartQuery->count();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * @return class-string<Model>|null
     */
    private function snapshotModelClass(): ?string
    {
        if (! interface_exists(SnapshotsApi::class)) {
            return null;
        }

        try {
            return CartSnapshotAccess::snapshotModelClass();
        } catch (Throwable) {
            return null;
        }
    }

    private function voucherRecord(): ?Model
    {
        $record = $this->record;

        if ($record === null) {
            return null;
        }

        $voucherClass = ModelClassGuard::assertModelClass(app(LifecycleApi::class)->voucherModelClass());

        return $record instanceof $voucherClass ? $record : null;
    }
}
