<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\PaymentMethods;

use AIArmada\CashierChip\Contracts\PaymentMethodStoreInterface;
use AIArmada\CashierChip\Features\PaymentMethods\Models\StoredPaymentMethod;
use AIArmada\CashierChip\Features\PaymentMethods\Persistence\PaymentMethodStore;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PaymentMethodStoreInterface::class, PaymentMethodStore::class);
        $this->app->instance('cashier-chip.models.stored-payment-method', StoredPaymentMethod::class);
    }
}
