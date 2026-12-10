<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Actions;

use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\Chip\Data\PaymentData;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Chip\Features\Collect\Api\PurchaseAnalytics;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class RefundChipPayment
{
    use AsAction;

    public function __construct(private PurchaseAnalytics $purchases) {}

    public function handle(string $purchaseId, ?int $amount = null): PurchaseData | PaymentData
    {
        if ($amount !== null) {
            Cashier::assertAmountWithinBounds($amount);
        }

        if (! $this->purchases->purchaseAccessibleForCurrentOwner($purchaseId)) {
            throw new AuthorizationException('Purchase is not accessible in the current owner scope.');
        }

        $purchase = Cashier::chip()->getPurchase($purchaseId);

        if (! $purchase->isPaid() || ! $purchase->canBeRefunded()) {
            throw new InvalidArgumentException('The purchase is not in a refundable state.');
        }

        if ($amount !== null && $amount > $purchase->getAmountInCents()) {
            throw new InvalidArgumentException('Refund amount cannot exceed the purchase total.');
        }

        return Cashier::chip()->refundPurchase($purchaseId, $amount);
    }
}
