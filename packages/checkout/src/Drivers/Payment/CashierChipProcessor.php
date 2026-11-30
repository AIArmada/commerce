<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Drivers\Payment;

use AIArmada\CashierChip\Billing\BillableModel as ChipBillableContract;
use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\Checkout\Contracts\PaymentCompensationInterface;
use AIArmada\Checkout\Data\PaymentRequest;
use AIArmada\Checkout\Data\PaymentResult;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Runtime\ResolvesProviderCustomerDetails;
use AIArmada\Checkout\Runtime\ResolvesProviderCustomerInterface;
use AIArmada\Checkout\Runtime\WebhookCapablePaymentProcessorInterface;
use AIArmada\Checkout\Support\CheckoutPaymentReference;
use AIArmada\Checkout\Support\ChipPaymentStatusMapper;
use AIArmada\Checkout\Support\ChipPurchasePayloadBuilder;
use AIArmada\Checkout\Support\NormalizesCallbackAmounts;
use AIArmada\Checkout\Support\ResolvesFrozenBillable;
use AIArmada\Chip\Facades\Chip;
use AIArmada\Chip\Gateways\ChipWebhookHandler;
use AIArmada\CommerceSupport\Contracts\Payment\WebhookHandlerInterface;
use Throwable;

final class CashierChipProcessor implements PaymentCompensationInterface, ResolvesProviderCustomerDetails, ResolvesProviderCustomerInterface, WebhookCapablePaymentProcessorInterface
{
    use NormalizesCallbackAmounts;
    use ResolvesFrozenBillable;

    public function __construct(
        private readonly ChipPurchasePayloadBuilder $payloadBuilder,
        private readonly ChipPaymentStatusMapper $statusMapper,
        private readonly ChipRefundGateway $refundGateway,
    ) {}

    public function getIdentifier(): string
    {
        return 'cashier-chip';
    }

    public function getName(): string
    {
        return 'Cashier CHIP';
    }

    public function isAvailable(CheckoutSession $session): bool
    {
        if (! class_exists(Cashier::class)) {
            return false;
        }

        return filled(config('chip.collect.brand_id'))
            && filled(config('chip.collect.api_key'));
    }

    public function getWebhookHandler(): WebhookHandlerInterface
    {
        return app(ChipWebhookHandler::class);
    }

    public function getWebhookPath(): string
    {
        return 'chip';
    }

    /** @return array{name?: mixed, email?: mixed, phone?: mixed} */
    public function resolveProviderCustomerDetails(object $billable, ?string $provider = null): array
    {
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
        if (! method_exists($billable, 'chipId')) {
            return null;
        }

        /** @var mixed $value */
        $value = $billable->chipId();

        return is_scalar($value) && mb_trim((string) $value) !== '' ? mb_trim((string) $value) : null;
    }

    public function createPayment(CheckoutSession $session, PaymentRequest $request): PaymentResult
    {
        try {
            if ($this->hasFrozenBillableIdentity($request)) {
                $frozenIdentity = $request->billableType !== null || $request->billableId !== null;

                if (! $frozenIdentity) {
                    // Explicit frozen guest: the session's current customer
                    // must not turn this replay into a billable charge.
                    return $this->createGuestPayment($session, $request);
                }

                $billable = $this->resolveFrozenBillableModel($session, $request);

                if (! $billable instanceof ChipBillableContract) {
                    return PaymentResult::failed('Cashier Chip could not resolve the frozen billable customer');
                }

                return $this->createBillablePayment(
                    customer: $billable,
                    session: $session,
                    request: $request,
                );
            }

            $customer = $session->billable instanceof ChipBillableContract
                ? $session->billable
                : $session->customer;

            if ($customer instanceof ChipBillableContract) {
                return $this->createBillablePayment(
                    customer: $customer,
                    session: $session,
                    request: $request,
                );
            }

            return $this->createGuestPayment($session, $request);
        } catch (Throwable $e) {
            return PaymentResult::uncertain($e->getMessage(), null, 'chip');
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handleCallback(array $payload): PaymentResult
    {
        try {
            $paymentId = $this->callbackString($payload['id'] ?? null);
            $paymentStatus = $this->statusMapper->fromCallbackPayload($payload);

            return new PaymentResult(
                status: $paymentStatus,
                paymentId: $paymentId,
                transactionId: null,
                amount: $this->minorAmount($payload['purchase']['total'] ?? null),
                currency: $this->currency($payload['purchase']['currency'] ?? null),
                gatewayResponse: $payload,
                provider: 'chip',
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
        return $this->refundGateway->refund($paymentId, $amount, $reason);
    }

    public function voidPayment(string $paymentId, ?string $reason = null): PaymentResult
    {
        return $this->refundGateway->voidPayment($paymentId, $reason);
    }

    public function checkStatus(string $paymentId): PaymentResult
    {
        try {
            $purchase = Chip::getPurchase($paymentId);

            $paymentStatus = $this->statusMapper->fromPurchaseStatus($purchase->status);
            $gatewayResponse = $purchase->toArray();

            return new PaymentResult(
                status: $paymentStatus,
                paymentId: $paymentId,
                transactionId: $purchase->reference_generated,
                amount: $purchase->purchase->total->getAmount(),
                currency: $purchase->getCurrency(),
                gatewayResponse: $gatewayResponse,
                provider: 'chip',
            );
        } catch (Throwable $e) {
            return PaymentResult::failed($e->getMessage(), [], $paymentId);
        }
    }

    private function createBillablePayment(
        ChipBillableContract $customer,
        CheckoutSession $session,
        PaymentRequest $request,
    ): PaymentResult {
        $metadata = array_merge($request->metadata, [
            'checkout_session_id' => CheckoutPaymentReference::forSession($session),
            'checkout_gateway' => $this->getIdentifier(),
        ]);

        $payment = $customer->charge($request->amount, null, [
            'product_name' => $request->description,
            'success_url' => $request->successUrl,
            'failure_url' => $request->failureUrl,
            'cancel_url' => $request->cancelUrl,
            'metadata' => $metadata,
            'reference' => CheckoutPaymentReference::forSession($session),
            'currency' => $request->currency,
            'idempotency_key' => $request->idempotencyKey ?? $this->payloadBuilder->idempotencyKey($session),
            'provider_customer_id' => $request->providerCustomerId,
            'provider_customer_frozen' => $request->providerCustomerFrozen,
            'client' => $request->client,
            'client_frozen' => $request->clientFrozen,
        ]);

        $checkoutUrl = $payment->checkoutUrl();
        $purchaseId = $payment->id();

        if ($checkoutUrl !== null) {
            return PaymentResult::pending(
                paymentId: $purchaseId,
                redirectUrl: $checkoutUrl,
                provider: 'chip',
            );
        }

        return PaymentResult::processing($purchaseId, 'chip');
    }

    private function createGuestPayment(CheckoutSession $session, PaymentRequest $request): PaymentResult
    {
        $purchase = Chip::createPurchase(
            $this->payloadBuilder->build($session, $request),
            $request->idempotencyKey ?? $this->payloadBuilder->idempotencyKey($session),
        );

        $checkoutUrl = $purchase->checkout_url;
        $purchaseId = $purchase->id;

        if ($checkoutUrl !== null) {
            return PaymentResult::pending(
                paymentId: $purchaseId,
                redirectUrl: $checkoutUrl,
                provider: 'chip',
            );
        }

        return PaymentResult::processing($purchaseId, 'chip');
    }
}
