<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\PaymentMethods;

use AIArmada\CashierChip\Contracts\PaymentMethodStoreInterface;
use AIArmada\CashierChip\Features\PaymentMethods\EntryPoints\Listeners\HandlePurchasePreauthorized;
use AIArmada\CashierChip\Features\PaymentMethods\Models\StoredPaymentMethod;
use AIArmada\CashierChip\Features\PaymentMethods\Persistence\PaymentMethodStore;
use AIArmada\Chip\Events\PurchasePaid;
use AIArmada\Chip\Events\PurchasePreauthorized;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PaymentMethodStoreInterface::class, PaymentMethodStore::class);
        $this->app->instance('cashier-chip.models.stored-payment-method', StoredPaymentMethod::class);
    }

    public function boot(): void
    {
        if (! class_exists(PurchasePaid::class)) {
            return;
        }

        Event::listen(PurchasePreauthorized::class, HandlePurchasePreauthorized::class);
    }
}
