<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Actions;

use AIArmada\Checkout\Support\CheckoutNotificationCallbackResolver;
use AIArmada\Checkout\Support\CheckoutPaymentReference;
use AIArmada\Checkout\Support\UniversalPaymentStatusMapper;
use AIArmada\CommerceSupport\Contracts\Payment\WebhookPayload;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final class ProcessCheckoutPaymentNotification
{
    use AsAction;

    public function __construct(
        private readonly HandleCheckoutPaymentCallback $handleCallback,
        private readonly CheckoutNotificationCallbackResolver $callbackResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $context
     * @param  array<int, string>  $expectedGateways
     */
    public function handle(
        array $payload,
        array $expectedGateways,
        ?string $callbackType = null,
        array $context = [],
        ?WebhookPayload $webhookPayload = null,
    ): void {
        if ($expectedGateways === []) {
            Log::warning('Checkout payment notification has no trusted gateway context', $this->logContext($context));

            return;
        }

        $sessionId = $this->extractSessionId($payload, $webhookPayload);

        if ($sessionId === null) {
            Log::warning('Checkout payment notification missing session reference', $this->logContext($context));

            return;
        }

        if (! Str::isUuid($sessionId)) {
            Log::warning('Checkout payment notification has invalid session reference format', $this->logContext($context, [
                'session_id' => $sessionId,
            ]));

            return;
        }

        $callbackType ??= $webhookPayload !== null
            ? UniversalPaymentStatusMapper::toCallbackType($webhookPayload->status)
            : $this->callbackResolver->resolveCallbackType($payload);

        if ($callbackType === null) {
            return;
        }

        $normalizedPayload = $this->mergeWebhookEvidence($payload, $webhookPayload);

        $result = $this->handleCallback->handle(
            sessionId: $sessionId,
            callbackType: $callbackType,
            payload: $normalizedPayload,
            expectedGateways: $expectedGateways,
        );

        if ($result->sessionNotFound) {
            Log::info('Checkout payment notification did not match an eligible session', $this->logContext($context, [
                'session_id' => $sessionId,
                'expected_gateways' => $expectedGateways,
            ]));
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractSessionId(array $payload, ?WebhookPayload $webhookPayload): ?string
    {
        $references = [];

        if ($webhookPayload !== null) {
            $references[] = $webhookPayload->reference;
            $references[] = Arr::get($webhookPayload->metadata, 'checkout_session_id');
        } else {
            $references[] = Arr::get($payload, 'reference');
            $references[] = Arr::get($payload, 'metadata.checkout_session_id');
            $references[] = Arr::get($payload, 'purchase.metadata.checkout_session_id');
            $references[] = Arr::get($payload, 'data.object.metadata.checkout_session_id');
            $references[] = Arr::get($payload, 'data.object.client_reference_id');
        }

        $resolvedSessionId = null;

        foreach ($references as $reference) {
            if (! is_string($reference) || $reference === '') {
                continue;
            }

            $sessionId = CheckoutPaymentReference::sessionId($reference);

            if ($sessionId === null) {
                continue;
            }

            $sessionId = mb_strtolower($sessionId);

            if ($resolvedSessionId !== null && $resolvedSessionId !== $sessionId) {
                return null;
            }

            $resolvedSessionId = $sessionId;
        }

        return $resolvedSessionId;
    }

    /**
     * Enrich the callback payload with normalized evidence from WebhookPayload
     * so CheckoutService's attempt fencing works uniformly for any gateway shape.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function mergeWebhookEvidence(array $payload, ?WebhookPayload $webhookPayload): array
    {
        if ($webhookPayload === null) {
            return $payload;
        }

        if ($webhookPayload->paymentId !== '') {
            $payload['payment_id'] = $webhookPayload->paymentId;
        }

        if ($webhookPayload->metadata !== []) {
            $existingMetadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
            $payload['metadata'] = array_replace($existingMetadata, $webhookPayload->metadata);
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function logContext(array $context, array $extra = []): array
    {
        $mergedContext = array_merge([
            'source' => 'checkout.payment_notification',
        ], $context, $extra);

        return array_filter($mergedContext, static fn (mixed $value): bool => $value !== null);
    }
}
