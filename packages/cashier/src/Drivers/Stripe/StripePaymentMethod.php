<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Drivers\Stripe;

use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\Cashier\Contracts\PaymentMethodContract;
use AIArmada\Cashier\Support\ActionGuard;
use AIArmada\Cashier\Support\NativeMethodOrigin;
use Exception;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use Laravel\Cashier\PaymentMethod;

/**
 * Wrapper for Stripe payment method.
 */
class StripePaymentMethod implements PaymentMethodContract
{
    protected PaymentMethod $paymentMethod;

    public function __construct(mixed $paymentMethod, protected ?BillableContract $billable = null)
    {
        if (! $paymentMethod instanceof PaymentMethod) {
            throw new InvalidArgumentException('StripePaymentMethod expects an instance of ' . PaymentMethod::class);
        }

        $this->paymentMethod = $paymentMethod;
    }

    public function id(): string
    {
        return $this->paymentMethod->asStripePaymentMethod()->id;
    }

    public function gateway(): string
    {
        return 'stripe';
    }

    public function brand(): ?string
    {
        return $this->paymentMethod->asStripePaymentMethod()->card?->brand;
    }

    public function lastFour(): ?string
    {
        return $this->paymentMethod->asStripePaymentMethod()->card?->last4;
    }

    public function expirationMonth(): ?int
    {
        return $this->paymentMethod->asStripePaymentMethod()->card?->exp_month;
    }

    public function expirationYear(): ?int
    {
        return $this->paymentMethod->asStripePaymentMethod()->card?->exp_year;
    }

    public function type(): string
    {
        return $this->paymentMethod->asStripePaymentMethod()->type;
    }

    public function isDefault(): bool
    {
        if (! $this->billable) {
            return false;
        }

        if (! method_exists($this->billable, 'defaultPaymentMethod')) {
            return false;
        }

        $default = $this->billable->defaultPaymentMethod();

        if ($default instanceof PaymentMethod) {
            return $default->asStripePaymentMethod()->id === $this->id();
        }

        if ($default instanceof PaymentMethodContract) {
            return $default->id() === $this->id();
        }

        return false;
    }

    public function owner(): ?BillableContract
    {
        return $this->billable;
    }

    /**
     * Delete the payment method.
     *
     * @throws Exception
     */
    public function delete(): void
    {
        $this->assertOwnedMethod('deletePaymentMethod');

        $this->paymentMethod->delete();
    }

    public function makeDefault(): void
    {
        $this->assertOwnedMethod('updateDefaultPaymentMethod');

        $methodId = mb_trim($this->paymentMethod->asStripePaymentMethod()->id);
        $this->callBillableMutation('updateDefaultPaymentMethod', $methodId);
    }

    private function callBillableMutation(string $method, mixed ...$arguments): void
    {
        if ($this->billable === null) {
            throw new InvalidArgumentException('Cannot mutate a payment method without a billable owner.');
        }

        $this->billable->{$method}(...$arguments);
    }

    private function assertOwnedMethod(string $mutation): void
    {
        if ($this->billable === null) {
            throw new InvalidArgumentException('Cannot mutate a payment method without a billable owner.');
        }

        ActionGuard::assertBillableInScope($this->billable);
        NativeMethodOrigin::assertNotProvidedByAny($this->billable, $mutation, ['chip']);

        $customerId = $this->billable->gatewayId('stripe');
        $customerId = is_string($customerId) ? mb_trim($customerId) : '';

        if ($customerId === '' || ! method_exists($this->billable, $mutation)) {
            throw new AuthorizationException('Payment method is not accessible for the current owner context.');
        }

        $stripeMethod = $this->paymentMethod->asStripePaymentMethod();
        $attachedCustomer = $stripeMethod->customer;
        $attachedCustomerId = is_string($attachedCustomer) ? $attachedCustomer : data_get($attachedCustomer, 'id');
        $methodId = is_string($stripeMethod->id) ? mb_trim($stripeMethod->id) : '';

        if ($methodId === '' || ! is_string($attachedCustomerId) || mb_trim($attachedCustomerId) !== $customerId) {
            throw new AuthorizationException('Payment method is not accessible for the current owner context.');
        }
    }

    public function asGatewayPaymentMethod(): PaymentMethod
    {
        return $this->paymentMethod;
    }

    /**
     * Convert to array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id(),
            'gateway' => $this->gateway(),
            'type' => $this->type(),
            'brand' => $this->brand(),
            'last_four' => $this->lastFour(),
            'expiration_month' => $this->expirationMonth(),
            'expiration_year' => $this->expirationYear(),
            'is_default' => $this->isDefault(),
        ];
    }

    public function toJson($options = 0): string
    {
        return json_encode($this->toArray(), $options) ?: '{}';
    }
}
