<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\PaymentMethods;

use AIArmada\CashierChip\Contracts\PaymentMethodStoreInterface;
use AIArmada\CashierChip\Features\PaymentMethods\EntryPoints\Listeners\HandlePurchasePreauthorized;
use AIArmada\CashierChip\Features\PaymentMethods\Models\StoredPaymentMethod;
use AIArmada\CashierChip\Features\PaymentMethods\Persistence\PaymentMethodStore;
use AIArmada\CashierChip\Platform\FeatureModule as FeatureModuleContract;
use AIArmada\Chip\Events\PurchasePreauthorized;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->singleton(PaymentMethodStoreInterface::class, PaymentMethodStore::class);
        $app->instance('cashier-chip.models.stored-payment-method', StoredPaymentMethod::class);
    }

    public function boot(Application $app): void
    {
        if (! class_exists(PurchasePreauthorized::class)) {
            return;
        }

        Event::listen(PurchasePreauthorized::class, HandlePurchasePreauthorized::class);
    }
}
