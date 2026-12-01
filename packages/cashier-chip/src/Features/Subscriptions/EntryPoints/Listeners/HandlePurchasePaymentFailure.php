<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\Subscriptions\EntryPoints\Listeners;

use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Features\Subscriptions\Actions\SyncChipPurchaseStatus;
use AIArmada\Chip\Events\PurchasePaymentFailure;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;

class HandlePurchasePaymentFailure
{
    public function handle(PurchasePaymentFailure $event): void
    {
        if (OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled && OwnerContext::resolve() === null) {
            return;
        }

        $purchase = $event->purchase;

        $clientId = $purchase->getClientId();

        if ($clientId === null) {
            return;
        }

        $billable = OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled
            ? Cashier::findBillableForWebhook($clientId)
            : Cashier::findBillable($clientId);

        if ($billable === null) {
            return;
        }

        SyncChipPurchaseStatus::make()->syncFailed($billable, $purchase, $event->payload);
    }
}
