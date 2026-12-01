<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\PaymentMethods\EntryPoints\Listeners;

use AIArmada\CashierChip\Billing\BillableModel;
use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Support\PaymentMethodMetadata;
use AIArmada\Chip\Events\PurchasePreauthorized;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Listens to chip package PurchasePreauthorized events.
 * Handles saving recurring tokens when a card is preauthorized without a charge.
 */
class HandlePurchasePreauthorized
{
    public function handle(PurchasePreauthorized $event): void
    {
        if (OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled && OwnerContext::resolve() === null) {
            return;
        }

        $purchase = $event->purchase;

        $clientId = $purchase->getClientId();

        if ($clientId === null) {
            return;
        }

        /** @var (Model&BillableModel)|null $billable */
        $billable = OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled
            ? Cashier::findBillableForWebhook($clientId)
            : Cashier::findBillable($clientId);

        if ($billable === null) {
            return;
        }

        $recurringToken = $purchase->recurring_token;

        if ($recurringToken === null) {
            return;
        }

        // Save the recurring token for future use
        $this->handleRecurringToken($billable, $recurringToken, $purchase->toArray());
    }

    /**
     * Handle recurring token from a purchase.
     *
     * @param  array<string, mixed>  $purchase
     */
    protected function handleRecurringToken(Model & BillableModel $billable, string $recurringToken, array $purchase): void
    {
        $transactionData = $purchase['transaction_data'] ?? [];
        $extra = is_array($transactionData) && is_array($transactionData['extra'] ?? null)
            ? $transactionData['extra']
            : [];
        $paymentMethod = is_array($transactionData) && is_string($transactionData['payment_method'] ?? null)
            ? $transactionData['payment_method']
            : null;

        Cashier::paymentMethodStore()->saveForBillable(
            new RecordReference($billable->getMorphClass(), (string) $billable->getKey()),
            $recurringToken,
            attributes: [
                'type' => $paymentMethod,
                'brand' => $paymentMethod,
                'last_four' => $this->lastFourFromMaskedPan($extra['masked_pan'] ?? null),
                'metadata' => PaymentMethodMetadata::fromPurchase($purchase, $paymentMethod),
            ],
            makeDefault: ! $billable->hasDefaultPaymentMethod(),
        );
    }

    /**
     * CHIP exposes card digits as the trailing digits of transaction_data.extra.masked_pan.
     */
    private function lastFourFromMaskedPan(mixed $maskedPan): ?string
    {
        if (! is_string($maskedPan) || preg_match('/(\d{4})$/', $maskedPan, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }
}
