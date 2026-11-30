<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Drivers\Payment;

use AIArmada\Checkout\Contracts\CurrencyAwarePaymentRefund;
use AIArmada\Checkout\Contracts\PaymentCompensationInterface;
use AIArmada\Checkout\Data\PaymentRequest;
use AIArmada\Checkout\Data\PaymentResult;
use AIArmada\Checkout\Data\PaymentStatus;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Runtime\WebhookCapablePaymentProcessorInterface;
use AIArmada\Checkout\Support\UniversalPaymentStatusMapper;
use AIArmada\CommerceSupport\Contracts\Payment\CustomerInterface;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentCustomerData;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentGatewayInterface;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentIntentInterface;
use AIArmada\CommerceSupport\Contracts\Payment\WebhookHandlerInterface;
use AIArmada\CommerceSupport\Data\WebhookRequestData;
use Akaunting\Money\Currency;
use Akaunting\Money\Money;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Universal adapter that bridges any commerce-support PaymentGatewayInterface
 * into checkout's native PaymentProcessorInterface + webhook + compensation pipeline.
 */
final readonly class PaymentGatewayAdapter implements CurrencyAwarePaymentRefund, PaymentCompensationInterface, WebhookCapablePaymentProcessorInterface
{
    public function __construct(
        private PaymentGatewayInterface $gateway,
    ) {}

    public function getIdentifier(): string
    {
        return $this->gateway->getName();
    }

    public function getName(): string
    {
        return $this->gateway->getDisplayName();
    }

    public function isAvailable(CheckoutSession $session): bool
    {
        return true;
    }

    public function getWebhookHandler(): WebhookHandlerInterface
    {
        return $this->gateway->getWebhookHandler();
    }

    public function getWebhookPath(): string
    {
        return $this->gateway->getName();
    }

    public function createPayment(CheckoutSession $session, PaymentRequest $request): PaymentResult
    {
        try {
            $checkoutable = new CheckoutSessionCheckoutable($session, $request);
            $customer = $this->buildCustomer($request);
            $options = array_filter([
                'success_url' => $request->successUrl,
                'failure_url' => $request->failureUrl,
                'cancel_url' => $request->cancelUrl,
                'webhook_url' => $this->resolveWebhookUrl(),
                'idempotency_key' => $request->idempotencyKey,
                'payment_method' => $request->paymentMethod,
                'metadata' => $request->metadata,
            ], static fn (mixed $value): bool => $value !== null);

            $intent = $this->gateway->createPayment($checkoutable, $customer, $options);

            return $this->toPaymentResult($intent);
        } catch (Throwable $e) {
            return PaymentResult::uncertain($e->getMessage(), null, $this->gateway->getName());
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handleCallback(array $payload): PaymentResult
    {
        try {
            $body = json_encode($payload, JSON_THROW_ON_ERROR);
            $parsed = $this->gateway->getWebhookHandler()->parseWebhook(new WebhookRequestData($body));

            return new PaymentResult(
                status: UniversalPaymentStatusMapper::toCheckoutStatus($parsed->status),
                paymentId: $parsed->paymentId !== '' ? $parsed->paymentId : null,
                transactionId: null,
                amount: $parsed->amount,
                currency: $parsed->currency,
                gatewayResponse: $parsed->rawData,
                provider: $parsed->gatewayName,
            );
        } catch (Throwable $e) {
            return PaymentResult::failed($e->getMessage());
        }
    }

    public function getRedirectUrl(CheckoutSession $session): ?string
    {
        return $session->payment_redirect_url;
    }

    public function refund(string $paymentId, int $amount, ?string $reason = null): PaymentResult
    {
        if (! $this->gateway->supports('refunds')) {
            return PaymentResult::processing($paymentId, $this->gateway->getName());
        }

        try {
            $existing = $this->gateway->getPayment($paymentId);

            return $this->refundInCurrency($paymentId, $amount, $existing->getAmount()->getCurrency()->getCurrency(), $reason);
        } catch (Throwable $e) {
            return PaymentResult::failed($e->getMessage(), [], $paymentId);
        }
    }

    public function refundInCurrency(string $paymentId, int $amount, string $currency, ?string $reason = null): PaymentResult
    {
        if (! $this->gateway->supports('refunds')) {
            return PaymentResult::processing($paymentId, $this->gateway->getName());
        }

        try {
            return $this->toPaymentResult($this->gateway->refundPayment($paymentId, new Money($amount, new Currency($currency))));
        } catch (Throwable $e) {
            return PaymentResult::failed($e->getMessage(), [], $paymentId);
        }
    }

    public function voidPayment(string $paymentId, ?string $reason = null): PaymentResult
    {
        try {
            $intent = $this->gateway->cancelPayment($paymentId);

            return $this->toPaymentResult($intent);
        } catch (Throwable $e) {
            return PaymentResult::failed($e->getMessage(), [], $paymentId);
        }
    }

    public function checkStatus(string $paymentId): PaymentResult
    {
        try {
            return $this->toPaymentResult($this->gateway->getPayment($paymentId));
        } catch (Throwable $e) {
            return PaymentResult::failed($e->getMessage(), [], $paymentId);
        }
    }

    public function unwrap(): PaymentGatewayInterface
    {
        return $this->gateway;
    }

    private function buildCustomer(PaymentRequest $request): ?CustomerInterface
    {
        if ($request->customerEmail === null || $request->customerEmail === '') {
            return null;
        }

        $client = $request->client;

        return new PaymentCustomerData(
            email: $request->customerEmail,
            name: $request->customerName,
            phone: $request->customerPhone,
            country: is_string($client['country'] ?? null) ? $client['country'] : null,
            billingStreetAddress: is_string($client['street_address'] ?? null) ? $client['street_address'] : null,
            billingCity: is_string($client['city'] ?? null) ? $client['city'] : null,
            billingState: is_string($client['state'] ?? null) ? $client['state'] : null,
            billingPostalCode: is_string($client['zip_code'] ?? null) ? $client['zip_code'] : null,
            billingCountry: is_string($client['country'] ?? null) ? $client['country'] : null,
            gatewayCustomerId: $request->providerCustomerId,
            metadata: $request->metadata,
        );
    }

    private function toPaymentResult(PaymentIntentInterface $intent): PaymentResult
    {
        $status = UniversalPaymentStatusMapper::toCheckoutStatus($intent->getStatus());
        $checkoutUrl = $intent->getCheckoutUrl();
        $amount = $intent->getAmount();

        if ($checkoutUrl !== null && ($status === PaymentStatus::Pending || $status === PaymentStatus::Processing)) {
            return new PaymentResult(
                status: PaymentStatus::Pending,
                paymentId: $intent->getPaymentId(),
                redirectUrl: $checkoutUrl,
                message: 'Payment pending - redirect required',
                amount: (int) $amount->getAmount(),
                currency: $amount->getCurrency()->getCurrency(),
                gatewayResponse: $intent->getRawResponse(),
                provider: $intent->getGatewayName(),
            );
        }

        return new PaymentResult(
            status: $status,
            paymentId: $intent->getPaymentId(),
            transactionId: $intent->getPaymentId(),
            amount: (int) $amount->getAmount(),
            currency: $amount->getCurrency()->getCurrency(),
            gatewayResponse: $intent->getRawResponse(),
            provider: $intent->getGatewayName(),
        );
    }

    private function resolveWebhookUrl(): ?string
    {
        if (! $this->gateway->supports('webhooks')) {
            return null;
        }

        $routeName = 'checkout.webhook.' . $this->getWebhookPath();

        if (Route::has($routeName)) {
            return route($routeName);
        }

        if (Route::has('checkout.webhook.gateway')) {
            return route('checkout.webhook.gateway', ['gateway' => $this->getWebhookPath()]);
        }

        return null;
    }
}
