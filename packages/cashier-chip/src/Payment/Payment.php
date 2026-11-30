<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Payment;

use AIArmada\CashierChip\Billing\BillableModel;
use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Exceptions\IncompletePayment;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Traits\ForwardsCalls;
use JsonSerializable;
use ReturnTypeWillChange;

/**
 * CHIP Payment (Purchase) wrapper class.
 *
 * CHIP uses "Purchase" as its payment object, similar to Stripe's PaymentIntent.
 */
class Payment implements Arrayable, Jsonable, JsonSerializable
{
    use ForwardsCalls;

    /**
     * @var (Model&BillableModel)|null
     */
    protected $customer;

    protected PurchaseData $purchase;

    public function __construct(PurchaseData $purchase)
    {
        $this->purchase = $purchase;
    }

    /**
     * @return mixed
     */
    public function __get(string $key)
    {
        return $this->purchase->{$key} ?? null;
    }

    public function id(): string
    {
        return $this->purchase->id;
    }

    public function amount(): string
    {
        return MoneyFormatter::formatMinor($this->rawAmount(), $this->currency());
    }

    /**
     * Get the raw total amount that will be paid (in cents/minor units).
     */
    public function rawAmount(): int
    {
        return $this->purchase->getAmountInCents();
    }

    public function currency(): string
    {
        return $this->purchase->getCurrency();
    }

    public function checkoutUrl(): ?string
    {
        return $this->purchase->getCheckoutUrl();
    }

    public function status(): string
    {
        return $this->purchase->status;
    }

    public function isSucceeded(): bool
    {
        return $this->purchase->isPaid();
    }

    public function isPending(): bool
    {
        return $this->purchase->isPending();
    }

    public function isExpired(): bool
    {
        return $this->purchase->status === 'expired';
    }

    public function isFailed(): bool
    {
        return $this->purchase->hasError();
    }

    public function isCancelled(): bool
    {
        return $this->purchase->isCancelled() || $this->purchase->status === 'released';
    }

    public function isRefunded(): bool
    {
        return $this->purchase->isRefunded();
    }

    public function requiresRedirect(): bool
    {
        return $this->isPending() && ! empty($this->checkoutUrl());
    }

    /**
     * Determine if the payment has funds on hold that can be captured.
     */
    public function requiresCapture(): bool
    {
        return $this->purchase->isOnHold();
    }

    public function isProcessing(): bool
    {
        return in_array($this->purchase->status, [
            'pending_execute',
            'pending_charge',
            'pending_capture',
            'pending_release',
            'pending_refund',
        ], true);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function capture(array $options = []): self
    {
        if (! $this->requiresCapture()) {
            return $this;
        }

        $capturedPurchase = Cashier::chip()->capturePurchase(
            $this->purchase->id,
            $options['amount'] ?? null
        );

        $this->purchase = $capturedPurchase;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function cancel(array $options = []): self
    {
        if ($this->isSucceeded() || $this->isCancelled()) {
            return $this;
        }

        // CHIP may not support direct cancellation, but we can release held funds.
        if ($this->requiresCapture()) {
            $releasedPurchase = Cashier::chip()->releasePurchase($this->purchase->id);
            $this->purchase = $releasedPurchase;
        }

        return $this;
    }

    public function refresh(): self
    {
        $this->purchase = Cashier::chip()->getPurchase($this->purchase->id);

        return $this;
    }

    public function recurringToken(): ?string
    {
        return $this->purchase->recurring_token;
    }

    /**
     * Validate if the payment was successful and throw an exception if not.
     *
     * @throws IncompletePayment
     */
    public function validate(): void
    {
        if ($this->requiresRedirect()) {
            throw IncompletePayment::requiresRedirect($this);
        }
        if ($this->isFailed()) {
            throw IncompletePayment::failed($this);
        }
        if ($this->isExpired()) {
            throw IncompletePayment::expired($this);
        }
    }

    /**
     * @phpstan-return (Model&BillableModel)|null
     */
    public function customer(): ?Model
    {
        if ($this->customer) {
            return $this->customer;
        }

        $clientId = $this->purchase->getClientId();

        if ($clientId) {
            return $this->customer = Cashier::findBillable($clientId);
        }

        return null;
    }

    /**
     * @phpstan-param Model&BillableModel $customer
     *
     * @return $this
     */
    public function setCustomer($customer): self
    {
        $this->customer = $customer;

        return $this;
    }

    public function asChipPurchase(): PurchaseData
    {
        return $this->purchase;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->purchase->toArray();
    }

    public function toJson($options = 0): string
    {
        return json_encode($this->jsonSerialize(), $options | JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    #[ReturnTypeWillChange]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
