<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Payment;

use AIArmada\CashierChip\Billing\BillableModel;
use AIArmada\CashierChip\Data\StoredPaymentMethodData;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;
use Illuminate\Database\Eloquent\Model;
use JsonSerializable;
use ReturnTypeWillChange;

/**
 * CHIP Payment Method (Recurring Token) wrapper class.
 *
 * CHIP uses "Recurring Token" for saved payment methods,
 * similar to Stripe's PaymentMethod.
 */
class PaymentMethod implements Arrayable, Jsonable, JsonSerializable
{
    /**
     * @phpstan-var Model&BillableModel
     */
    protected $owner;

    /** @var array<string, mixed> */
    protected array $recurringToken;

    protected ?StoredPaymentMethodData $storedPaymentMethod = null;

    /**
     * @param  array<string, mixed>|StoredPaymentMethodData  $recurringToken
     *
     * @phpstan-param Model&BillableModel $owner
     */
    public function __construct(Model $owner, array | StoredPaymentMethodData $recurringToken)
    {
        $this->owner = $owner;

        if ($recurringToken instanceof StoredPaymentMethodData) {
            $this->storedPaymentMethod = $recurringToken;
            $this->recurringToken = [
                'id' => $recurringToken->recurringToken(),
                'payment_method' => $recurringToken->type,
                'description' => data_get($recurringToken->metadata, 'description'),
            ];

            return;
        }

        $this->recurringToken = $recurringToken;
    }

    /**
     * @return mixed
     */
    public function __get(string $key)
    {
        return $this->recurringToken[$key] ?? null;
    }

    public function id(): ?string
    {
        $id = $this->storedPaymentMethod?->recurringToken() ?? ($this->recurringToken['id'] ?? null);

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * Get the card brand when the local payment-method record has one.
     */
    public function brand(): ?string
    {
        return $this->storedPaymentMethod?->brand;
    }

    /**
     * Get the last four digits when the local payment-method record has them.
     */
    public function lastFour(): ?string
    {
        return $this->storedPaymentMethod?->last_four;
    }

    public function expirationMonth(): ?int
    {
        return null;
    }

    public function expirationYear(): ?int
    {
        return null;
    }

    public function cardBrand(): ?string
    {
        return $this->brand();
    }

    public function cardLastFour(): ?string
    {
        return $this->lastFour();
    }

    public function cardExpMonth(): ?int
    {
        return $this->expirationMonth();
    }

    public function cardExpYear(): ?int
    {
        return $this->expirationYear();
    }

    public function chipToken(): ?string
    {
        return $this->id();
    }

    public function type(): string
    {
        $type = $this->storedPaymentMethod->type ?? ($this->recurringToken['payment_method'] ?? null);

        return is_string($type) ? $type : '';
    }

    public function isDefault(): bool
    {
        if ($this->storedPaymentMethod instanceof StoredPaymentMethodData) {
            return (bool) $this->storedPaymentMethod->is_default;
        }

        $defaultMethod = $this->owner->defaultPaymentMethod();

        return $defaultMethod instanceof self && $this->id() === $defaultMethod->id();
    }

    public function delete(): void
    {
        $paymentMethodId = $this->id();

        if ($paymentMethodId === null) {
            return;
        }

        $this->owner->deletePaymentMethod($paymentMethodId);
    }

    /**
     * @return Model
     */
    public function owner()
    {
        return $this->owner;
    }

    /** @return array<string, mixed> */
    public function asChipRecurringToken(): array
    {
        if ($this->storedPaymentMethod instanceof StoredPaymentMethodData) {
            return [
                'id' => $this->storedPaymentMethod->recurringToken(),
                'payment_method' => $this->storedPaymentMethod->type,
                'description' => data_get($this->storedPaymentMethod->metadata, 'description'),
            ];
        }

        return $this->recurringToken;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id(),
            'type' => $this->type(),
            'brand' => $this->brand(),
            'last_4' => $this->lastFour(),
            'is_default' => $this->isDefault(),
        ];
    }

    /**
     * @param  int  $options
     */
    public function toJson($options = 0): string
    {
        return json_encode($this->jsonSerialize(), $options | JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    #[ReturnTypeWillChange]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
