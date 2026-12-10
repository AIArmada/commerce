<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\Subscriptions;

use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Features\Subscriptions\Actions\ClaimRenewalAttempt;
use AIArmada\CashierChip\Features\Subscriptions\Actions\CreateChipSubscription;
use AIArmada\CashierChip\Features\Subscriptions\Actions\RenewSubscriptions;
use AIArmada\CashierChip\Features\Subscriptions\Actions\SyncChipPurchaseStatus;
use AIArmada\CashierChip\Features\Subscriptions\Api\CreateSubscription;
use AIArmada\CashierChip\Features\Subscriptions\Api\SubscriptionsApi;
use AIArmada\CashierChip\Features\Subscriptions\EntryPoints\Commands\RenewSubscriptionsCommand;
use AIArmada\CashierChip\Features\Subscriptions\EntryPoints\Listeners\HandlePurchasePaid;
use AIArmada\CashierChip\Features\Subscriptions\EntryPoints\Listeners\HandlePurchasePaymentFailure;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\CashierChip\Features\Subscriptions\Models\SubscriptionItem;
use AIArmada\CashierChip\Features\Subscriptions\Queries\EloquentSubscriptionsApi;
use AIArmada\CashierChip\Platform\FeatureModule as FeatureModuleContract;
use AIArmada\Chip\Events\PurchasePaid;
use AIArmada\Chip\Events\PurchasePaymentFailure;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        Cashier::useSubscriptionModel(Subscription::class);
        Cashier::useSubscriptionItemModel(SubscriptionItem::class);

        $app->bind(CreateSubscription::class, CreateChipSubscription::class);
        $app->bind(SubscriptionsApi::class, EloquentSubscriptionsApi::class);
        $app->bind(ClaimRenewalAttempt::class);
        $app->bind(RenewSubscriptions::class);
        $app->bind(SyncChipPurchaseStatus::class);
    }

    public function boot(Application $app): void
    {
        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands([
                RenewSubscriptionsCommand::class,
            ]);
        });

        if (! class_exists(PurchasePaid::class)) {
            return;
        }

        Event::listen(PurchasePaid::class, HandlePurchasePaid::class);
        Event::listen(PurchasePaymentFailure::class, HandlePurchasePaymentFailure::class);
    }
}
