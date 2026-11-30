<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Drivers\Payment;

use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\Cashier\Contracts\PaymentContract;
use AIArmada\Cashier\GatewayManager;
use AIArmada\Checkout\Data\PaymentRequest;
use AIArmada\Checkout\Data\PaymentResult;
use AIArmada\Checkout\Data\PaymentStatus;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Runtime\ProviderAwarePaymentProcessorInterface;
use AIArmada\Checkout\Runtime\ResolvesProviderCustomerDetails;
use AIArmada\Checkout\Runtime\ResolvesProviderCustomerInterface;
use AIArmada\Checkout\Runtime\WebhookCapablePaymentProcessorInterface;
use AIArmada\Checkout\Support\CheckoutPaymentReference;
use AIArmada\Checkout\Support\ResolvesFrozenBillable;
use AIArmada\CommerceSupport\Contracts\Payment\WebhookHandlerInterface;
use Throwable;

/**
 * Cashier multi-gateway payment processor.
 *
 * Uses the Cashier package which wraps multiple payment gateways.
 * Requires a Billable customer model for payment processing.
 */
final class CashierProcessor implements ProviderAwarePaymentProcessorInterface, ResolvesProviderCustomerDetails, ResolvesProviderCustomerInterface, WebhookCapablePaymentProcessorInterface
{
    use ResolvesFrozenBillable;

    public function getIdentifier(): string
    {
        return 'cashier';
    }

    public function getName(): string
    {
        return 'Cashier (Multi-Gateway)';
    }

    public function getWebhookHandler(): WebhookHandlerInterface
    {
        return app(StripeWebhookHandler::class);
    }

    public function getWebhookPath(): string
    {
        return 'stripe';
    }

    /** @return array{name?: mixed, email?: mixed, phone?: mixed} */
    public function resolveProviderCustomerDetails(object $billable, ?string $provider = null): array
    {
        if (($provider ?? $this->resolveProvider()) !== 'chip') {
            return [];
        }

        return [
            'name' => method_exists($billable, 'chipName') ? $billable->chipName() : null,
            'email' => method_exists($billable, 'chipEmail') ? $billable->chipEmail() : null,
            'phone' => method_exists($billable, 'chipPhone') ? $billable->chipPhone() : null,
        ];
    }

    public function resolveProviderCustomerId(
        object $billable,
        CheckoutSession $session,
        ?string $provider = null,
    ): ?string {
        $resolvedProvider = is_string($provider) && mb_trim($provider) !== ''
            ? mb_strtolower(mb_trim($provider))
            : mb_strtolower((string) $this->resolveProvider());

        $method = match ($resolvedProvider) {
            'stripe' => 'stripeId',
            'chip' => 'chipId',
            default => null,
        };

        if ($method === null || ! method_exists($billable, $method)) {
            return null;
        }

        /** @var mixed $value */
        $value = $billable->{$method}();

        return is_scalar($value) && mb_trim((string) $value) !== '' ? mb_trim((string) $value) : null;
    }

    public function isAvailable(CheckoutSession $session): bool
    {
        if (! class_exists(GatewayManager::class)) {
            return false;
        }

        $frozen = $this->frozenBillableRequestFromSession($session);

        if ($frozen !== null && $this->hasFrozenBillableIdentity($frozen)) {
            return $this->resolveFrozenBillableModel($session, $frozen) instanceof BillableContract;
        }

        return $session->billable instanceof BillableContract;
    }

    /**
     * The concrete provider is the explicitly selected one, or the current
     * cashier default when no provider was selected. Freezing it into the
     * attempt identity keeps a default change from re-routing a replay.
     */
    public function resolveProvider(?string $selectedProvider = null): ?string
    {
        $selectedProvider = is_string($selectedProvider) ? mb_trim($selectedProvider) : '';

        if ($selectedProvider !== '') {
            return $selectedProvider;
        }

        return (string) app(GatewayManager::class)->getDefaultDriver();
    }

    public function createPayment(CheckoutSession $session, PaymentRequest $request): PaymentResult
    {
        try {
            $billable = $this->hasFrozenBillableIdentity($request)
                ? $this->resolveFrozenBillableModel($session, $request)
                : $session->billable;

            if (! $billable instanceof BillableContract) {
                return PaymentResult::failed('Cashier requires a billable customer model');
            }

            $options = $this->buildChargeOptions($session, $request);
            $requestedProvider = is_string($request->provider) && mb_trim($request->provider) !== ''
                ? mb_trim($request->provider)
                : null;
            $gateway = app(GatewayManager::class)->gateway($requestedProvider);
            $provider = $gateway->name();
            $payment = $gateway->charge($billable, $request->amount, $request->paymentMethod, $options);

            return $this->toPaymentResult($payment, $provider);
        } catch (Throwable $e) {
            $requestedProvider = is_string($request->provider) && mb_trim($request->provider) !== ''
                ? mb_trim($request->provider)
                : null;

            return PaymentResult::uncertain($e->getMessage(), null, $requestedProvider);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handleCallback(array $payload): PaymentResult
    {
        try {
            // Stripe event payloads carry the event id (`evt_*`) at the top
            // level; the payment object id lives under `data.object.id`.
            // Storing the event id would break refunds, voids, and status
            // checks, so prefer the nested payment id and only fall back to
            // top-level ids for non-Stripe payload shapes.
            $paymentId = data_get($payload, 'data.object.id')
                ?? $payload['id']
                ?? $payload['payment_id']
                ?? null;
            $paymentId = is_string($paymentId) && mb_trim($paymentId) !== ''
                ? mb_trim($paymentId)
                : null;
            $status = data_get($payload, 'data.object.payment_status')
                ?? data_get($payload, 'data.object.status')
                ?? $payload['status']
                ?? 'unknown';
            $status = is_string($status) ? mb_strtolower(mb_trim($status)) : 'unknown';

            $paymentStatus = match ($status) {
                'completed', 'complete', 'success', 'succeeded', 'paid' => PaymentStatus::Completed,
                'failed', 'error', 'payment_failed' => PaymentStatus::Failed,
                'cancelled', 'canceled', 'expired' => PaymentStatus::Cancelled,
                'refunded' => PaymentStatus::Refunded,
                'partially_refunded' => PaymentStatus::PartiallyRefunded,
                'pending', 'unpaid' => PaymentStatus::Pending,
                'pending_refund', 'attempted_refund' => PaymentStatus::Processing,
                default => PaymentStatus::Processing,
            };

            $amount = $this->minorAmount(
                data_get($payload, 'data.object.amount_received')
                ?? data_get($payload, 'data.object.amount_total')
                ?? data_get($payload, 'data.object.amount')
                ?? $payload['amount']
                ?? null,
            );
            $currency = $this->currency(data_get($payload, 'data.object.currency') ?? $payload['currency'] ?? null);

            if ($paymentStatus === PaymentStatus::Completed && ($amount === null || $currency === null)) {
                return PaymentResult::failed(
                    'Cashier callback is missing integer amount or currency evidence.',
                    paymentId: $paymentId,
                );
            }

            return new PaymentResult(
                status: $paymentStatus,
                paymentId: $paymentId,
                transactionId: is_string($payload['transaction_id'] ?? null) ? $payload['transaction_id'] : null,
                message: is_string($payload['message'] ?? null) ? $payload['message'] : null,
                amount: $amount,
                currency: $currency,
                gatewayResponse: $payload,
                provider: is_string($payload['provider'] ?? null) ? $payload['provider'] : null,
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
        return $this->refundForProvider('', $paymentId, $amount, $reason);
    }

    public function refundForProvider(
        string $provider,
        string $paymentId,
        int $amount,
        ?string $reason = null,
    ): PaymentResult {
        try {
            $gateway = app(GatewayManager::class)->gateway($provider !== '' ? $provider : null);

            $refund = $gateway->refund($paymentId, $amount);
            $response = $refund instanceof PaymentContract ? $refund->toArray() : (array) $refund;
            $status = $refund instanceof PaymentContract ? $refund->status() : data_get($response, 'status');
            $status = is_string($status) ? mb_strtolower(mb_trim($status)) : null;
            $paymentStatus = match ($status) {
                'refunded' => PaymentStatus::Refunded,
                'partially_refunded' => PaymentStatus::PartiallyRefunded,
                'pending_refund', 'attempted_refund' => PaymentStatus::Processing,
                'failed', 'error', 'blocked' => PaymentStatus::Failed,
                // A response that cannot be classified is not proof that the
                // provider completed the refund. PaymentContract implementations
                // may expose the provider's definitive refund state separately.
                default => $refund instanceof PaymentContract && $refund->isRefunded()
                    ? PaymentStatus::Refunded
                    : PaymentStatus::Processing,
            };

            $transactionId = $this->refundTransactionId(
                $refund,
                $response,
                $paymentId,
            );

            return new PaymentResult(
                status: $paymentStatus,
                paymentId: $paymentId,
                transactionId: $transactionId,
                amount: $amount,
                message: $paymentStatus === PaymentStatus::Processing
                    ? 'Refund is being processed by the payment provider'
                    : ($paymentStatus === PaymentStatus::Failed ? 'Payment provider could not process the refund' : 'Refund processed successfully'),
                gatewayResponse: $response,
                provider: $gateway->name(),
            );
        } catch (Throwable $e) {
            return PaymentResult::failed("Refund failed: {$e->getMessage()}", [], $paymentId);
        }
    }

    public function voidPayment(string $paymentId, ?string $reason = null): PaymentResult
    {
        return $this->voidPaymentForProvider('', $paymentId, $reason);
    }

    public function voidPaymentForProvider(
        string $provider,
        string $paymentId,
        ?string $reason = null,
    ): PaymentResult {
        try {
            $gateway = app(GatewayManager::class)->gateway($provider !== '' ? $provider : null);

            if (method_exists($gateway, 'cancelPurchase')) {
                $cancelled = $gateway->cancelPurchase($paymentId);

                return new PaymentResult(
                    status: PaymentStatus::Cancelled,
                    paymentId: $paymentId,
                    message: 'Payment voided successfully',
                    gatewayResponse: $this->gatewayResponse($cancelled),
                    provider: $gateway->name(),
                );
            }

            $payment = $gateway->findPayment($paymentId);

            if ($payment === null) {
                return PaymentResult::failed('Payment not found', [], $paymentId);
            }

            $gatewayPayment = $payment->asGatewayPayment();

            if (! is_object($gatewayPayment) || ! method_exists($gatewayPayment, 'cancel')) {
                return PaymentResult::failed(
                    'The payment provider does not support voiding this payment',
                    [],
                    $paymentId,
                );
            }

            $cancelled = $gatewayPayment->cancel();

            return new PaymentResult(
                status: PaymentStatus::Cancelled,
                paymentId: $paymentId,
                message: 'Payment voided successfully',
                gatewayResponse: $this->gatewayResponse($cancelled),
                provider: $gateway->name(),
            );
        } catch (Throwable $e) {
            return PaymentResult::failed("Payment void failed: {$e->getMessage()}", [], $paymentId);
        }
    }

    public function checkStatus(string $paymentId): PaymentResult
    {
        return $this->checkStatusForProvider('', $paymentId);
    }

    public function checkStatusForProvider(string $provider, string $paymentId): PaymentResult
    {
        try {
            $payment = app(GatewayManager::class)
                ->gateway($provider !== '' ? $provider : null)
                ->findPayment($paymentId);

            if ($payment === null) {
                return PaymentResult::failed('Payment not found', [], $paymentId);
            }

            $providerStatus = mb_strtolower($payment->status());
            $status = $this->mapPaymentStatus($payment, $providerStatus);

            return new PaymentResult(
                status: $status,
                paymentId: $payment->id(),
                redirectUrl: $payment->redirectUrl(),
                amount: $payment->rawAmount(),
                currency: $payment->currency(),
                message: $providerStatus,
                gatewayResponse: $payment->toArray(),
                provider: $payment->gateway(),
            );
        } catch (Throwable $e) {
            return PaymentResult::failed($e->getMessage(), [], $paymentId);
        }
    }

    private function mapPaymentStatus(PaymentContract $payment, ?string $providerStatus = null): PaymentStatus
    {
        $providerStatus ??= mb_strtolower($payment->status());

        return match ($providerStatus) {
            'refunded' => PaymentStatus::Refunded,
            'partially_refunded' => PaymentStatus::PartiallyRefunded,
            'pending_refund', 'attempted_refund' => PaymentStatus::Processing,
            'failed', 'error' => PaymentStatus::Failed,
            'cancelled', 'canceled', 'expired' => PaymentStatus::Cancelled,
            'pending', 'created' => PaymentStatus::Pending,
            default => match (true) {
                $payment->isSucceeded() => PaymentStatus::Completed,
                $payment->isFailed() => PaymentStatus::Failed,
                $payment->isCanceled() => PaymentStatus::Cancelled,
                $payment->isPending() => PaymentStatus::Pending,
                default => PaymentStatus::Processing,
            },
        };
    }

    private function minorAmount(mixed $amount): ?int
    {
        if (is_int($amount)) {
            return $amount >= 0 ? $amount : null;
        }

        if (! is_string($amount) || ! preg_match('/^\d+$/', mb_trim($amount))) {
            return null;
        }

        $validated = filter_var($amount, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0],
        ]);

        return is_int($validated) ? $validated : null;
    }

    private function currency(mixed $currency): ?string
    {
        if (! is_string($currency)) {
            return null;
        }

        $currency = mb_strtoupper(mb_trim($currency));

        return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildChargeOptions(CheckoutSession $session, PaymentRequest $request): array
    {
        $description = $request->description ?? 'Payment';
        $metadata = array_merge($request->metadata, [
            'checkout_session_id' => CheckoutPaymentReference::forSession($session),
            'checkout_gateway' => $this->getIdentifier(),
        ]);

        $idempotencyKey = is_string($request->idempotencyKey) && mb_trim($request->idempotencyKey) !== ''
            ? mb_trim($request->idempotencyKey)
            : ($request->metadata['checkout_idempotency_key'] ?? null);

        return [
            'description' => $description,
            'product_name' => $description,
            'success_url' => $request->successUrl,
            'failure_url' => $request->failureUrl,
            'cancel_url' => $request->cancelUrl,
            'currency' => $request->currency,
            'reference' => CheckoutPaymentReference::forSession($session),
            'metadata' => $metadata,
            'idempotency_key' => $idempotencyKey,
            'provider_customer_id' => $request->providerCustomerId,
            'provider_customer_frozen' => $request->providerCustomerFrozen,
            'client' => $request->client,
            'client_frozen' => $request->clientFrozen,
        ];
    }

    private function toPaymentResult(PaymentContract $payment, string $provider): PaymentResult
    {
        $response = $payment->toArray();
        $paymentId = $payment->id();
        $redirectUrl = $payment->redirectUrl();
        $status = mb_strtolower($payment->status());
        $amount = $payment->rawAmount();
        $currency = $payment->currency();
        $transactionId = $this->stringValue(
            $response['transaction_id'] ?? $response['reference_generated'] ?? $response['reference'] ?? null,
        );

        if ($paymentId === '') {
            return new PaymentResult(
                status: PaymentStatus::Failed,
                message: 'Cashier did not return a payment identifier.',
                amount: $amount,
                currency: $currency,
                gatewayResponse: $response,
                provider: $provider,
            );
        }

        if ($redirectUrl !== null && $redirectUrl !== '') {
            return new PaymentResult(
                status: PaymentStatus::Pending,
                paymentId: $paymentId,
                redirectUrl: $redirectUrl,
                message: 'Payment pending - redirect required',
                amount: $amount,
                currency: $currency,
                gatewayResponse: $response,
                provider: $provider,
            );
        }

        $paymentStatus = $this->paymentStatus($payment, $status);

        return new PaymentResult(
            status: $paymentStatus,
            paymentId: $paymentId,
            transactionId: $transactionId,
            message: $this->stringValue($response['message'] ?? null) ?? ($status !== '' ? $status : null),
            amount: $amount,
            currency: $currency,
            gatewayResponse: $response,
            provider: $provider,
        );
    }

    /**
     * Extract a provider-side refund operation id when one is exposed. Some
     * gateways return the original payment object after creating a refund;
     * that original id is deliberately excluded here.
     *
     * @param  array<string, mixed>  $response
     */
    private function refundTransactionId(mixed $refund, array $response, string $paymentId): ?string
    {
        $candidates = [
            data_get($response, 'refund_id'),
            data_get($response, 'transaction_id'),
            data_get($response, 'refund.id'),
            data_get($response, 'id'),
            $refund instanceof PaymentContract ? $refund->id() : null,
        ];

        foreach ($candidates as $candidate) {
            if (! is_scalar($candidate)) {
                continue;
            }

            $candidate = mb_trim((string) $candidate);

            if ($candidate !== '' && $candidate !== $paymentId) {
                return $candidate;
            }
        }

        return null;
    }

    private function paymentStatus(PaymentContract $payment, string $status): PaymentStatus
    {
        if ($payment->isSucceeded() || in_array($status, ['completed', 'succeeded', 'success', 'paid', 'cleared', 'settled'], true)) {
            return PaymentStatus::Completed;
        }

        if ($payment->isFailed() || in_array($status, ['failed', 'error', 'blocked'], true)) {
            return PaymentStatus::Failed;
        }

        if ($payment->isCanceled() || in_array($status, ['cancelled', 'canceled', 'expired'], true)) {
            return PaymentStatus::Cancelled;
        }

        if ($payment->isPending() || in_array($status, ['pending', 'created', 'viewed', 'requires_action', 'requires_confirmation'], true)) {
            return PaymentStatus::Pending;
        }

        return PaymentStatus::Processing;
    }

    private function stringValue(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = mb_trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function gatewayResponse(mixed $response): array
    {
        if ($response instanceof PaymentContract) {
            return $response->toArray();
        }

        return is_array($response) ? $response : ['response' => $response];
    }
}
