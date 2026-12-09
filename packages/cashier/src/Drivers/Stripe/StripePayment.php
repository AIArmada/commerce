<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Drivers\Stripe;

use AIArmada\Cashier\Contracts\PaymentContract;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Payment;
use Stripe\Charge;

class StripePayment implements PaymentContract
{
    protected Payment $payment;

    private ?Charge $cachedCharge = null;

    private bool $chargeResolved = false;

    public function __construct(mixed $payment)
    {
        if (! $payment instanceof Payment) {
            throw new InvalidArgumentException('StripePayment expects an instance of ' . Payment::class);
        }

        $this->payment = $payment;
    }

    public function id(): string
    {
        return (string) $this->payment->asStripePaymentIntent()->id;
    }

    public function gateway(): string
    {
        return 'stripe';
    }

    public function isPending(): bool
    {
        return $this->payment->requiresAction() || $this->payment->requiresPaymentMethod();
    }

    public function isSucceeded(): bool
    {
        return $this->payment->isSucceeded();
    }

    public function isFailed(): bool
    {
        return $this->status() === 'requires_payment_method';
    }

    public function isExpired(): bool
    {
        return $this->payment->isCanceled() && $this->status() === 'expired';
    }

    public function isCancelled(): bool
    {
        return $this->payment->isCanceled();
    }

    public function isCanceled(): bool
    {
        return $this->isCancelled();
    }

    public function requiresAction(): bool
    {
        return $this->payment->requiresAction();
    }

    public function isRefunded(): bool
    {
        $charge = $this->latestCharge();

        return $charge !== null && ($charge->amount_refunded ?? 0) > 0;
    }

    public function requiresRedirect(): bool
    {
        return $this->payment->requiresAction();
    }

    public function redirectUrl(): ?string
    {
        if (! $this->requiresRedirect()) {
            return null;
        }

        $paymentIntent = $this->payment->asStripePaymentIntent();

        /** @var string|null $url */
        $url = Arr::get($paymentIntent->toArray(), 'next_action.redirect_to_url.url');

        return $url;
    }

    public function redirect(): RedirectResponse
    {
        $url = $this->redirectUrl();

        if (! is_string($url) || $url === '') {
            throw new InvalidArgumentException('Stripe payment requires action but no redirect URL is available.');
        }

        return redirect()->to($url);
    }

    public function receiptUrl(): ?string
    {
        return $this->latestCharge()?->receipt_url;
    }

    private function latestCharge(): ?Charge
    {
        if ($this->chargeResolved) {
            return $this->cachedCharge;
        }

        $this->chargeResolved = true;

        $latestCharge = $this->payment->asStripePaymentIntent()->latest_charge;

        if ($latestCharge instanceof Charge) {
            return $this->cachedCharge = $latestCharge;
        }

        if (! is_string($latestCharge) || $latestCharge === '') {
            return null;
        }

        return $this->cachedCharge = Cashier::stripe()->charges->retrieve($latestCharge);
    }

    public function currency(): string
    {
        return mb_strtoupper((string) $this->payment->asStripePaymentIntent()->currency);
    }

    public function amount(): string
    {
        return $this->payment->amount();
    }

    public function rawAmount(): int
    {
        return (int) $this->payment->rawAmount();
    }

    public function status(): string
    {
        return $this->payment->asStripePaymentIntent()->status;
    }

    /**
     * @return array<string, mixed>
     */
    public function metadata(): array
    {
        $metadata = Arr::get($this->payment->asStripePaymentIntent()->toArray(), 'metadata', []);

        return is_array($metadata) ? $metadata : [];
    }

    public function errorCode(): ?string
    {
        return null;
    }

    public function validate(): static
    {
        $this->payment->validate();

        return $this;
    }

    public function asGatewayPayment(): Payment
    {
        return $this->payment;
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
            'status' => $this->status(),
            'currency' => $this->currency(),
            'amount' => $this->amount(),
            'raw_amount' => $this->rawAmount(),
            'is_succeeded' => $this->isSucceeded(),
            'is_pending' => $this->isPending(),
            'is_failed' => $this->isFailed(),
            'requires_redirect' => $this->requiresRedirect(),
        ];
    }

    public function toJson(int $options = 0): string
    {
        return json_encode($this->toArray(), $options | JSON_THROW_ON_ERROR);
    }
}
