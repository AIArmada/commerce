<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\Subscriptions;

use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Features\Subscriptions\Actions\ClaimRenewalAttempt;
use AIArmada\CashierChip\Features\Subscriptions\Actions\CreateChipSubscription;
use AIArmada\CashierChip\Features\Subscriptions\Actions\RenewSubscriptions;
use AIArmada\CashierChip\Features\Subscriptions\Actions\SyncChipPurchaseStatus;
use AIArmada\CashierChip\Features\Subscriptions\Api\CreateSubscription;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\CashierChip\Features\Subscriptions\Models\SubscriptionItem;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Cashier::useSubscriptionModel(Subscription::class);
        Cashier::useSubscriptionItemModel(SubscriptionItem::class);

        $this->app->bind(CreateSubscription::class, CreateChipSubscription::class);
        $this->app->bind(ClaimRenewalAttempt::class);
        $this->app->bind(RenewSubscriptions::class);
        $this->app->bind(SyncChipPurchaseStatus::class);
    }
}
