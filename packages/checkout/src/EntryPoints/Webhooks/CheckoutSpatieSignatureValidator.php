<?php

declare(strict_types=1);

namespace AIArmada\Checkout\EntryPoints\Webhooks;

use AIArmada\Checkout\Support\CheckoutPaymentReference;
use AIArmada\Checkout\Support\CheckoutWebhookRegistry;
use AIArmada\CommerceSupport\Contracts\Payment\WebhookHandlerInterface;
use AIArmada\CommerceSupport\Data\WebhookRequestData;
use AIArmada\CommerceSupport\EntryPoints\Http\WebhookRequestMapper;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Spatie\WebhookClient\SignatureValidator\SignatureValidator;
use Spatie\WebhookClient\WebhookConfig;
use Throwable;

final class CheckoutSpatieSignatureValidator implements SignatureValidator
{
    public function __construct(
        private readonly ?CheckoutWebhookRegistry $webhookRegistry = null,
    ) {}

    public function isValid(Request $request, WebhookConfig $config): bool
    {
        // Gateways sign the body, not URL query parameters. Spatie stores request input.
        if ($request->query->count() !== 0) {
            return false;
        }

        $webhookKey = $this->resolveWebhookKey($request, $config);

        if ($webhookKey === null) {
            return false;
        }

        $handler = $this->registry()->handlerForKey($webhookKey);

        if (! $handler instanceof WebhookHandlerInterface) {
            return false;
        }

        $payloadRequest = $this->toPayloadWebhookRequest($request);

        if (! $this->hasKnownPayloadShape($handler, $payloadRequest)) {
            return false;
        }

        if (! (bool) config('checkout.webhooks.verify_signature', true)) {
            if (app()->environment('production')) {
                Log::channel(config('checkout.webhooks.log_channel') ?? config('logging.default'))
                    ->error('Checkout webhook signature verification cannot be disabled in production');

                return false;
            }

            return true;
        }

        try {
            return $handler->verifyWebhook(WebhookRequestMapper::fromRequest($request));
        } catch (Throwable $exception) {
            Log::channel(config('checkout.webhooks.log_channel') ?? config('logging.default'))
                ->warning('Checkout webhook signature verification failed', [
                    'webhook_key' => $webhookKey,
                    'exception_type' => $exception::class,
                ]);

            return false;
        }
    }

    private function resolveWebhookKey(Request $request, WebhookConfig $config): ?string
    {
        $route = $request->route();
        $key = $this->registry()->keyForConfigName($config->name);

        if ($key === null) {
            return null;
        }

        if ($route instanceof Route) {
            $routeName = $route->getName();

            if ($routeName === 'checkout.webhook.gateway') {
                return $route->parameter('gateway') === $key ? $key : null;
            }

            if (! is_string($routeName) || $routeName !== $config->name) {
                return null;
            }
        }

        return $key;
    }

    private function hasKnownPayloadShape(WebhookHandlerInterface $handler, WebhookRequestData $request): bool
    {
        try {
            if (! $handler->isPaymentEvent($request)) {
                return false;
            }

            $parsed = $handler->parseWebhook($request);

            $references = [$parsed->reference, $parsed->metadata['checkout_session_id'] ?? null];

            foreach ($references as $reference) {
                if (is_string($reference) && CheckoutPaymentReference::sessionId($reference) !== null) {
                    return true;
                }
            }

            return false;
        } catch (Throwable) {
            return false;
        }
    }

    private function toPayloadWebhookRequest(Request $request): WebhookRequestData
    {
        $mapped = WebhookRequestMapper::fromRequest($request);

        if ($mapped->body !== '') {
            return $mapped;
        }

        $formPayload = $request->request->all();

        if ($formPayload === []) {
            return $mapped;
        }

        $encoded = json_encode($formPayload);

        return new WebhookRequestData(
            body: is_string($encoded) ? $encoded : '',
            headers: $mapped->headers,
        );
    }

    private function registry(): CheckoutWebhookRegistry
    {
        return $this->webhookRegistry ?? app(CheckoutWebhookRegistry::class);
    }
}
