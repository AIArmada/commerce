<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Features\Reservations;

use AIArmada\Cart\Events\CartCleared;
use AIArmada\Cart\Events\CartDestroyed;
use AIArmada\Cart\Events\ItemAdded;
use AIArmada\Cart\Facades\Cart;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\CashierChip\Events\PaymentSucceeded;
use AIArmada\Inventory\Contracts\BatchReservationInvalidator;
use AIArmada\Inventory\Contracts\CheckoutReservationServiceInterface;
use AIArmada\Inventory\Features\Reservations\Actions\AllocateCartInventory;
use AIArmada\Inventory\Features\Reservations\Actions\InvalidateBatchReservations;
use AIArmada\Inventory\Features\Reservations\Api\ActiveAllocationCount;
use AIArmada\Inventory\Features\Reservations\Api\CartStockAllocation;
use AIArmada\Inventory\Features\Reservations\Api\CartStockReservations;
use AIArmada\Inventory\Features\Reservations\Api\CartStockValidation;
use AIArmada\Inventory\Features\Reservations\Api\ReservationReconciliation;
use AIArmada\Inventory\Features\Reservations\Api\ReservationsApi;
use AIArmada\Inventory\Features\Reservations\EntryPoints\Cart\CartManagerWithInventory;
use AIArmada\Inventory\Features\Reservations\EntryPoints\Console\CleanupExpiredAllocationsCommand;
use AIArmada\Inventory\Features\Reservations\EntryPoints\Listeners\CommitInventoryOnPayment;
use AIArmada\Inventory\Features\Reservations\EntryPoints\Listeners\DeductInventoryFromOrder;
use AIArmada\Inventory\Features\Reservations\EntryPoints\Listeners\ReleaseInventoryFromOrder;
use AIArmada\Inventory\Features\Reservations\EntryPoints\Listeners\ReleaseInventoryOnCartClear;
use AIArmada\Inventory\Features\Reservations\EntryPoints\Listeners\ValidateInventoryOnAdd;
use AIArmada\Inventory\Features\Reservations\Persistence\CheckoutReservationService;
use AIArmada\Inventory\Features\Reservations\Persistence\InventoryAllocationService;
use AIArmada\Inventory\Features\Reservations\Queries\ActiveAllocationCountQuery;
use AIArmada\Inventory\Features\Reservations\Queries\CartStockValidationQuery;
use AIArmada\Inventory\Features\Reservations\Queries\EloquentReservationsApi;
use AIArmada\Inventory\Features\Reservations\Queries\ReservationReconciliationQuery;
use AIArmada\Inventory\Platform\FeatureModule as FeatureModuleContract;
use AIArmada\Orders\Events\InventoryDeductionRequired;
use AIArmada\Orders\Events\InventoryReleaseRequired;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->singleton(InventoryAllocationService::class);
        $app->alias(InventoryAllocationService::class, CartStockReservations::class);
        $app->bind(CartStockAllocation::class, AllocateCartInventory::class);
        $app->bind(CartStockValidation::class, CartStockValidationQuery::class);
        $app->singleton(ActiveAllocationCount::class, ActiveAllocationCountQuery::class);
        $app->singleton(ReservationReconciliation::class, ReservationReconciliationQuery::class);
        $app->alias(InventoryAllocationService::class, 'inventory.allocations');
        $app->singleton(CheckoutReservationService::class);
        $app->bind(CheckoutReservationServiceInterface::class, CheckoutReservationService::class);
        $app->bind(BatchReservationInvalidator::class, InvalidateBatchReservations::class);
        $app->bind(ReservationsApi::class, EloquentReservationsApi::class);
    }

    public function boot(Application $app): void
    {
        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands([
                CleanupExpiredAllocationsCommand::class,
            ]);
        });

        $this->registerCartIntegration($app);
        $this->registerPaymentIntegration();

        if (! config('inventory.orders.enabled', true)) {
            return;
        }

        if (class_exists(InventoryDeductionRequired::class)) {
            Event::listen(InventoryDeductionRequired::class, DeductInventoryFromOrder::class);
        }

        if (class_exists(InventoryReleaseRequired::class)) {
            Event::listen(InventoryReleaseRequired::class, ReleaseInventoryFromOrder::class);
        }
    }

    private function registerCartIntegration(Application $app): void
    {
        if (! config('inventory.cart.enabled', true)) {
            return;
        }

        if (! interface_exists(CartManagerInterface::class)) {
            return;
        }

        if (class_exists(CartCleared::class)) {
            Event::listen(
                CartCleared::class,
                [ReleaseInventoryOnCartClear::class, 'handleCleared']
            );
        }

        if (class_exists(CartDestroyed::class)) {
            Event::listen(
                CartDestroyed::class,
                [ReleaseInventoryOnCartClear::class, 'handleDestroyed']
            );
        }

        if (class_exists(ItemAdded::class)) {
            Event::listen(
                ItemAdded::class,
                ValidateInventoryOnAdd::class
            );
        }

        $app->extend('cart', function ($manager, $app) {
            if ($manager instanceof CartManagerWithInventory) {
                return $manager;
            }

            $proxy = CartManagerWithInventory::fromCartManager($manager);
            $proxy->setAllocationService($app->make(InventoryAllocationService::class));

            if (class_exists(Cart::class)) {
                Cart::clearResolvedInstance('cart');
            }

            return $proxy;
        });
    }

    private function registerPaymentIntegration(): void
    {
        if (! config('inventory.payment.auto_commit', true)) {
            return;
        }

        if (class_exists(PaymentSucceeded::class)) {
            Event::listen(
                PaymentSucceeded::class,
                CommitInventoryOnPayment::class
            );
        }

        if (class_exists(\AIArmada\Cashier\Events\PaymentSucceeded::class)) {
            Event::listen(
                \AIArmada\Cashier\Events\PaymentSucceeded::class,
                CommitInventoryOnPayment::class
            );
        }

        $customEvents = config('inventory.payment.events', []);

        foreach ($customEvents as $eventClass) {
            if (class_exists($eventClass)) {
                Event::listen($eventClass, CommitInventoryOnPayment::class);
            }
        }
    }
}
