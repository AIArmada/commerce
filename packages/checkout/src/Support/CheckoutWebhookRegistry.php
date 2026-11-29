<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Support;

use AIArmada\Checkout\Runtime\PaymentGatewayResolverInterface;
use AIArmada\Checkout\Runtime\PaymentProcessorInterface;
use AIArmada\Checkout\Runtime\WebhookCapablePaymentProcessorInterface;
use AIArmada\CommerceSupport\Contracts\Payment\WebhookHandlerInterface;

/**
 * Resolves registered checkout webhook endpoints, their Spatie config definitions,
 * expected payment gateway identifiers, and WebhookHandlerInterface instances.
 */
final class CheckoutWebhookRegistry
{
    /** @var array<string, array{path: string, config: string, gateways: array<int, string>, headers: array<int, string>}>|null */
    private ?array $cachedDefinitions = null;

    /** @var array<string, PaymentProcessorInterface> */
    private array $cachedProcessors = [];

    private mixed $cachedConfiguration = null;

    public function __construct(
        private readonly PaymentGatewayResolverInterface $resolver,
    ) {}

    /**
     * Build the merged map of webhook route definitions from registered
     * webhook-capable processors and explicit `checkout.routes.webhooks` config.
     *
     * @return array<string, array{path: string, config: string, gateways: array<int, string>, headers: array<int, string>}>
     */
    public function definitions(): array
    {
        $processors = $this->resolver->getAvailable();
        $configured = config('checkout.routes.webhooks', []);

        if ($this->cachedDefinitions !== null && $this->cachedProcessors === $processors && $this->cachedConfiguration === $configured) {
            return $this->cachedDefinitions;
        }

        $definitions = [];

        foreach ($processors as $identifier => $processor) {
            if (! $processor instanceof WebhookCapablePaymentProcessorInterface) {
                continue;
            }

            $key = mb_trim($processor->getWebhookPath(), '/');

            if ($key === '') {
                continue;
            }

            if (! isset($definitions[$key])) {
                $definitions[$key] = [
                    'path' => $key,
                    'config' => "checkout.webhook.{$key}",
                    'gateways' => [],
                    'headers' => [],
                ];
            }

            if (! in_array($identifier, $definitions[$key]['gateways'], true)) {
                $definitions[$key]['gateways'][] = $identifier;
            }

            foreach ($processor->getWebhookHandler()->getSignatureHeaders() as $header) {
                $normalized = mb_strtolower(mb_trim($header));

                if ($normalized !== '' && ! in_array($normalized, $definitions[$key]['headers'], true)) {
                    $definitions[$key]['headers'][] = $normalized;
                }
            }
        }

        if (is_array($configured)) {
            foreach ($configured as $key => $webhook) {
                if (! is_string($key) || $key === '' || ! is_array($webhook)) {
                    continue;
                }

                $path = is_string($webhook['path'] ?? null) && $webhook['path'] !== ''
                    ? $webhook['path']
                    : ($definitions[$key]['path'] ?? $key);
                $configName = is_string($webhook['config'] ?? null) && $webhook['config'] !== ''
                    ? $webhook['config']
                    : ($definitions[$key]['config'] ?? "checkout.webhook.{$key}");
                $gateways = is_array($webhook['gateways'] ?? null)
                    ? array_values(array_filter($webhook['gateways'], static fn (mixed $v): bool => is_string($v) && $v !== ''))
                    : ($definitions[$key]['gateways'] ?? [$key]);
                $headers = is_array($webhook['headers'] ?? null)
                    ? array_values(array_filter($webhook['headers'], static fn (mixed $v): bool => is_string($v) && $v !== ''))
                    : ($definitions[$key]['headers'] ?? []);

                $definitions[$key] = [
                    'path' => $path,
                    'config' => $configName,
                    'gateways' => $gateways,
                    'headers' => $headers,
                ];
            }
        }

        $this->cachedProcessors = $processors;
        $this->cachedConfiguration = $configured;

        return $this->cachedDefinitions = $definitions;
    }

    /**
     * Resolve the webhook route key (e.g. 'chip', 'stripe', 'toyyibpay') for a Spatie config name.
     */
    public function keyForConfigName(string $configName): ?string
    {
        foreach ($this->definitions() as $key => $definition) {
            if ($definition['config'] === $configName) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Resolve expected payment gateway identifiers for a webhook key.
     *
     * @return array<int, string>
     */
    public function expectedGatewaysForKey(string $key): array
    {
        return $this->definitions()[$key]['gateways'] ?? [];
    }

    /**
     * Resolve the WebhookHandlerInterface for a webhook key or gateway identifier.
     */
    public function handlerForKey(string $key): ?WebhookHandlerInterface
    {
        $definition = $this->definitions()[$key] ?? null;
        $candidateGateways = $definition !== null ? $definition['gateways'] : [$key];

        foreach ($candidateGateways as $gatewayId) {
            if (! $this->resolver->hasGateway($gatewayId)) {
                continue;
            }

            $processor = $this->resolver->resolve($gatewayId);

            if ($processor instanceof WebhookCapablePaymentProcessorInterface) {
                return $processor->getWebhookHandler();
            }
        }

        return null;
    }
}
