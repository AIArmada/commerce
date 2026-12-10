<?php

declare(strict_types=1);

namespace AIArmada\Checkout\EntryPoints\Webhooks;

use AIArmada\Checkout\Actions\ProcessCheckoutPaymentNotification;
use AIArmada\Checkout\Support\CheckoutWebhookRegistry;
use AIArmada\CommerceSupport\Contracts\Payment\WebhookHandlerInterface;
use AIArmada\CommerceSupport\Contracts\Payment\WebhookPayload;
use AIArmada\CommerceSupport\Data\WebhookRequestData;
use AIArmada\CommerceSupport\Features\Webhooks\Api\ProcessWebhookCall;
use Illuminate\Support\Facades\Log;
use Spatie\WebhookClient\Jobs\ProcessWebhookJob;
use Throwable;

final class ProcessCheckoutWebhook extends ProcessWebhookJob
{
    private ?WebhookPayload $parsedPayload = null;

    private bool $payloadParsed = false;

    public function handle(): void
    {
        app(ProcessWebhookCall::class)->process(
            webhookCallId: (int) $this->webhookCall->getKey(),
            processEvent: function (string $eventType, array $payload): void {
                $this->processEvent($eventType, $payload);
            },
            extractEventType: fn (array $payload): string => $this->extractEventType($payload),
            extractEventId: fn (array $payload): ?string => $this->extractEventId($payload),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function extractEventType(array $payload): string
    {
        $eventType = $this->parseWebhookPayload($payload)?->eventType;

        if (is_string($eventType) && $eventType !== '' && $eventType !== 'unknown') {
            return $eventType;
        }

        foreach (['event_type', 'event', 'type'] as $key) {
            $candidate = $payload[$key] ?? null;

            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }
        }

        return 'unknown';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function extractEventId(array $payload): ?string
    {
        $parsed = $this->parseWebhookPayload($payload);

        if ($parsed?->eventId !== null && $parsed->eventId !== '') {
            return $parsed->eventId;
        }

        foreach ([$payload['event_id'] ?? null, $payload['id'] ?? null] as $candidate) {
            if (is_scalar($candidate) && (string) $candidate !== '') {
                return (string) $candidate;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function processEvent(string $eventType, array $payload): void
    {
        $registry = app(CheckoutWebhookRegistry::class);
        $gateway = $this->gatewayForWebhookCall($registry);

        if ($gateway === null) {
            Log::warning('Checkout webhook has no configured gateway route', [
                'webhook_call_id' => $this->webhookCall->id,
                'webhook_config' => $this->webhookCall->name,
            ]);

            return;
        }

        $expectedGateways = $registry->expectedGatewaysForKey($gateway);

        if ($expectedGateways === []) {
            Log::warning('Checkout webhook has no expected payment gateways', [
                'webhook_call_id' => $this->webhookCall->id,
                'gateway' => $gateway,
            ]);

            return;
        }

        $parsed = $this->parseWebhookPayload($payload);

        if ($parsed === null) {
            return;
        }

        app(ProcessCheckoutPaymentNotification::class)->handle(
            payload: $payload,
            expectedGateways: $expectedGateways,
            context: [
                'source' => 'checkout.webhook',
                'event_type' => $eventType,
                'webhook_call_id' => $this->webhookCall->id,
                'gateway' => $gateway,
            ],
            webhookPayload: $parsed,
        );
    }

    private function gatewayForWebhookCall(CheckoutWebhookRegistry $registry): ?string
    {
        return $registry->keyForConfigName((string) $this->webhookCall->name);
    }

    private function resolveHandler(): ?WebhookHandlerInterface
    {
        $registry = app(CheckoutWebhookRegistry::class);
        $key = $this->gatewayForWebhookCall($registry);

        return $key !== null ? $registry->handlerForKey($key) : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function parseWebhookPayload(array $payload): ?WebhookPayload
    {
        if ($this->payloadParsed) {
            return $this->parsedPayload;
        }

        $this->payloadParsed = true;
        $handler = $this->resolveHandler();

        if ($handler === null) {
            return null;
        }

        try {
            return $this->parsedPayload = $handler->parseWebhook($this->toWebhookRequestData($payload));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function toWebhookRequestData(array $payload): WebhookRequestData
    {
        $encoded = json_encode($payload);
        $headers = is_array($this->webhookCall->headers) ? $this->webhookCall->headers : [];

        return new WebhookRequestData(
            body: is_string($encoded) ? $encoded : '{}',
            headers: $headers,
        );
    }
}
