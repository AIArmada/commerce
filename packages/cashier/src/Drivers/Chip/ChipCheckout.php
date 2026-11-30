<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Drivers\Chip;

use AIArmada\Cashier\Contracts\CheckoutContract;
use AIArmada\Cashier\Contracts\CustomerContract;
use AIArmada\Chip\Contracts\PurchaseStatus;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\CommerceSupport\Support\MoneyFormatter;

/**
 * Wrapper for CHIP checkout session (purchase).
 */
class ChipCheckout implements CheckoutContract
{
    public function __construct(
        protected PurchaseData $purchase
    ) {}

    public function id(): string
    {
        return $this->purchase->id;
    }

    public function gateway(): string
    {
        return 'chip';
    }

    public function url(): string
    {
        return $this->purchase->getCheckoutUrl() ?? '';
    }

    public function successUrl(): string
    {
        return $this->purchase->success_redirect ?? '';
    }

    public function cancelUrl(): string
    {
        return $this->purchase->cancel_redirect ?? $this->purchase->failure_redirect ?? '';
    }

    public function status(): string
    {
        return $this->purchase->status;
    }

    public function paymentStatus(): string
    {
        return match ($this->purchaseStatus()) {
            PurchaseStatus::PAID,
            PurchaseStatus::CLEARED,
            PurchaseStatus::SETTLED => 'paid',
            PurchaseStatus::CREATED,
            PurchaseStatus::SENT,
            PurchaseStatus::VIEWED,
            PurchaseStatus::OVERDUE,
            PurchaseStatus::PENDING_EXECUTE,
            PurchaseStatus::PENDING_CAPTURE,
            PurchaseStatus::PENDING_CHARGE,
            PurchaseStatus::PENDING_RELEASE,
            PurchaseStatus::PENDING_REFUND => 'unpaid',
            PurchaseStatus::EXPIRED => 'expired',
            PurchaseStatus::CANCELLED,
            PurchaseStatus::RELEASED => 'cancelled',
            PurchaseStatus::ERROR,
            PurchaseStatus::BLOCKED,
            PurchaseStatus::CHARGEBACK => 'failed',
            PurchaseStatus::REFUNDED => 'refunded',
            PurchaseStatus::HOLD,
            PurchaseStatus::PREAUTHORIZED => 'authorized',
        };
    }

    public function isComplete(): bool
    {
        return $this->purchaseStatus()->isSuccessful();
    }

    public function isSuccessful(): bool
    {
        return $this->purchaseStatus()->isSuccessful();
    }

    public function isPending(): bool
    {
        return in_array($this->purchaseStatus(), [
            PurchaseStatus::CREATED,
            PurchaseStatus::SENT,
            PurchaseStatus::VIEWED,
            PurchaseStatus::OVERDUE,
            PurchaseStatus::PENDING_EXECUTE,
            PurchaseStatus::PENDING_CAPTURE,
            PurchaseStatus::PENDING_CHARGE,
            PurchaseStatus::PENDING_RELEASE,
            PurchaseStatus::PENDING_REFUND,
        ]);
    }

    public function isExpired(): bool
    {
        return $this->purchaseStatus() === PurchaseStatus::EXPIRED;
    }

    /**
     * Get the total amount in cents.
     */
    public function rawTotal(): int
    {
        // Use the Purchase's nested PurchaseDetails object
        return $this->purchase->purchase->getTotalInCents();
    }

    public function total(): string
    {
        return MoneyFormatter::formatMinorWithCode($this->rawTotal(), $this->currency());
    }

    public function currency(): string
    {
        return mb_strtoupper($this->purchase->purchase->currency);
    }

    public function customer(): ?CustomerContract
    {
        // Would need to resolve from CHIP
        return null;
    }

    /**
     * Get the recurring token from this purchase (if available).
     */
    public function recurringToken(): ?string
    {
        return $this->purchase->recurring_token;
    }

    public function asGatewayCheckout(): PurchaseData
    {
        return $this->purchase;
    }

    private function purchaseStatus(): PurchaseStatus
    {
        return PurchaseStatus::from($this->purchase->status);
    }
}
