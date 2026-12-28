<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Drivers\Payment;

use AIArmada\CommerceSupport\Contracts\Payment\PaymentIntentInterface;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentStatus;
use AIArmada\CommerceSupport\Contracts\Payment\ValidatesWebhookConfiguration;
use AIArmada\CommerceSupport\Contracts\Payment\WebhookHandlerInterface;
use AIArmada\CommerceSupport\Contracts\Payment\WebhookPayload;
use AIArmada\CommerceSupport\Data\WebhookRequestData;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use RuntimeException;
use Stripe\Webhook;
use Throwable;

/**
 * Stripe webhook handler implementing commerce-support's universal WebhookHandlerInterface.
 */
final class StripeWebhookHandler implements ValidatesWebhookConfiguration, WebhookHandlerInterface
{
    public function validateWebhookConfiguration(): void
    {
        if (! class_exists(Webhook::class) || ! filled(config('checkout.webhooks.stripe.secret'))) {
            throw new RuntimeException('Checkout Stripe webhook verification requires CHECKOUT_STRIPE_WEBHOOK_SECRET in production.');
        }
    }

    public function verifyWebhook(WebhookRequestData $request): bool
    {
        if (! class_exists(Webhook::class)) {
            return false;
        }

        $signature = $request->header('Stripe-Signature');
        $secret = config('checkout.webhooks.stripe.secret');

        if (! is_string($signature) || $signature === '' || ! is_string($secret) || $secret === '') {
            return false;
        }

        try {
            Webhook::constructEvent($request->body, $signature, $secret);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function parseWebhook(WebhookRequestData $request): WebhookPayload
    {
        $payload = json_decode($request->body, true);

        if (! is_array($payload) || ! is_string($payload['type'] ?? null) || ! is_array(data_get($payload, 'data.object'))) {
            throw new InvalidArgumentException('Stripe webhook payload is missing required event structure.');
        }

        $eventType = $payload['type'];
        /** @var array<string, mixed> $object */
        $object = data_get($payload, 'data.object', []);
        $paymentId = is_string($object['id'] ?? null) ? $object['id'] : '';
        $metadata = is_array($object['metadata'] ?? null) ? $object['metadata'] : [];
        $reference = is_string($metadata['checkout_session_id'] ?? null)
            ? $metadata['checkout_session_id']
            : (is_string($object['client_reference_id'] ?? null) ? $object['client_reference_id'] : null);

        $rawAmount = $object['amount_total'] ?? $object['amount_received'] ?? $object['amount'] ?? null;
        $amount = is_int($rawAmount) ? $rawAmount : (is_numeric($rawAmount) ? (int) $rawAmount : null);
        $rawCurrency = $object['currency'] ?? null;
        $currency = is_string($rawCurrency) && $rawCurrency !== '' ? mb_strtoupper(mb_trim($rawCurrency)) : null;

        $eventId = is_string($payload['id'] ?? null) && $payload['id'] !== '' ? $payload['id'] : null;
        $created = $payload['created'] ?? null;

        return new WebhookPayload(
            eventType: $eventType,
            paymentId: $paymentId,
            status: $this->mapStatus($eventType, $object),
            reference: $reference,
            gatewayName: 'stripe',
            occurredAt: is_int($created) ? CarbonImmutable::createFromTimestamp($created) : CarbonImmutable::now(),
            rawData: $payload,
            amount: $amount,
            currency: $currency,
            eventId: $eventId,
            metadata: $metadata,
        );
    }

    public function getEventType(WebhookRequestData $request): string
    {
        $payload = json_decode($request->body, true);

        if (! is_array($payload) || ! is_string($payload['type'] ?? null) || $payload['type'] === '') {
            return 'unknown';
        }

        return $payload['type'];
    }

    public function isPaymentEvent(WebhookRequestData $request): bool
    {
        $payload = json_decode($request->body, true);

        return is_array($payload)
            && is_string($payload['type'] ?? null)
            && $payload['type'] !== ''
            && is_array(data_get($payload, 'data.object'));
    }

    public function getPaymentFromWebhook(WebhookRequestData $request): ?PaymentIntentInterface
    {
        return null;
    }

    /**
     * @return array<int, string>
     */
    public function getSignatureHeaders(): array
    {
        return ['stripe-signature'];
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function mapStatus(string $eventType, array $object): PaymentStatus
    {
        if ($eventType === 'charge.refunded') {
            return $this->mapChargeRefundedStatus($object);
        }

        $terminalEventStatus = match ($eventType) {
            'payment_intent.payment_failed', 'checkout.session.async_payment_failed', 'charge.failed' => PaymentStatus::FAILED,
            'payment_intent.canceled', 'checkout.session.expired' => PaymentStatus::CANCELLED,
            default => null,
        };

        if ($terminalEventStatus !== null) {
            return $terminalEventStatus;
        }

        $rawStatus = $object['payment_status'] ?? $object['status'] ?? null;
        $normalized = is_string($rawStatus) ? mb_strtolower(mb_trim($rawStatus)) : '';

        return match ($normalized) {
            'paid', 'succeeded', 'complete', 'completed' => PaymentStatus::PAID,
            'pending', 'unpaid', 'requires_payment_method', 'requires_confirmation' => PaymentStatus::PENDING,
            'requires_action' => PaymentStatus::REQUIRES_ACTION,
            'processing' => PaymentStatus::PROCESSING,
            'failed', 'payment_failed' => PaymentStatus::FAILED,
            'canceled', 'cancelled' => PaymentStatus::CANCELLED,
            'expired' => PaymentStatus::EXPIRED,
            'refunded' => PaymentStatus::REFUNDED,
            'partially_refunded' => PaymentStatus::PARTIALLY_REFUNDED,
            default => match ($eventType) {
                'payment_intent.succeeded', 'checkout.session.completed', 'charge.succeeded' => PaymentStatus::PAID,
                'payment_intent.payment_failed', 'charge.failed' => PaymentStatus::FAILED,
                'payment_intent.canceled', 'checkout.session.expired' => PaymentStatus::CANCELLED,
                default => PaymentStatus::PROCESSING,
            },
        };
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function mapChargeRefundedStatus(array $object): PaymentStatus
    {
        $refunded = $object['refunded'] ?? null;

        if ($refunded === true) {
            return PaymentStatus::REFUNDED;
        }

        $amount = $object['amount'] ?? null;
        $amountRefunded = $object['amount_refunded'] ?? null;

        if (is_numeric($amount) && is_numeric($amountRefunded) && (int) $amount > 0 && (int) $amountRefunded >= (int) $amount) {
            return PaymentStatus::REFUNDED;
        }

        if ($refunded === false || is_numeric($amountRefunded)) {
            return PaymentStatus::PARTIALLY_REFUNDED;
        }

        return PaymentStatus::REFUNDED;
    }
}
