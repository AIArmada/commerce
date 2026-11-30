<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Drivers\Payment;

use AIArmada\Checkout\Contracts\PaymentCompensationInterface;
use AIArmada\Checkout\Data\PaymentRequest;
use AIArmada\Checkout\Data\PaymentResult;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Runtime\ResolvesProviderCustomerDetails;
use AIArmada\Checkout\Runtime\ResolvesProviderCustomerInterface;
use AIArmada\Checkout\Runtime\WebhookCapablePaymentProcessorInterface;
use AIArmada\Checkout\Support\ChipPaymentStatusMapper;
use AIArmada\Checkout\Support\ChipPurchasePayloadBuilder;
use AIArmada\Checkout\Support\NormalizesCallbackAmounts;
use AIArmada\Chip\Facades\Chip;
use AIArmada\Chip\Features\Collect\Api\PurchaseMirror;
use AIArmada\Chip\Gateways\ChipWebhookHandler;
use AIArmada\CommerceSupport\Contracts\Payment\WebhookHandlerInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ChipProcessor implements PaymentCompensationInterface, ResolvesProviderCustomerDetails, ResolvesProviderCustomerInterface, WebhookCapablePaymentProcessorInterface
{
    use NormalizesCallbackAmounts;

    public function __construct(
        private readonly ChipPurchasePayloadBuilder $payloadBuilder,
        private readonly ChipPaymentStatusMapper $statusMapper,
        private readonly ChipRefundGateway $refundGateway,
    ) {}

    public function getIdentifier(): string
    {
        return 'chip';
    }

    public function getName(): string
    {
        return 'CHIP Direct';
    }

    public function isAvailable(CheckoutSession $session): bool
    {
        if (! class_exists(Chip::class)) {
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
            $purchase = Chip::createPurchase(
                $this->payloadBuilder->build($session, $request),
                $request->idempotencyKey,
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

            $gatewayResponse = $purchase->toArray();
            $this->syncPurchaseMirror($gatewayResponse);

            $paymentStatus = $this->statusMapper->fromPurchaseStatus($purchase->status);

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

    /**
     * Persist the purchase payload fetched from the API so the local mirror
     * stays current even when webhooks cannot reach the application.
     *
     * Mirror sync must never fail verification, so failures only log.
     *
     * @param  array<string, mixed>  $payload
     */
    private function syncPurchaseMirror(array $payload): void
    {
        try {
            app(PurchaseMirror::class)->storePurchasePayload($payload);
        } catch (Throwable $exception) {
            Log::warning('CHIP purchase mirror sync failed during status check.', [
                'purchase_id' => $payload['id'] ?? null,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
