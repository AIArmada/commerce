<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Queries;

use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookProviderRegistry;
use InvalidArgumentException;
use LogicException;

final class InMemoryWebhookProviderRegistry implements WebhookProviderRegistry
{
    /** @var array<string, string> */
    private array $ownerConfigKeys = [];

    public function register(string $provider, string $ownerConfigKey): void
    {
        if ($provider === '' || $ownerConfigKey === '') {
            throw new InvalidArgumentException('A webhook provider name and owner config key are required to register a webhook provider.');
        }

        $existing = $this->ownerConfigKeys[$provider] ?? null;

        if ($existing !== null && $existing !== $ownerConfigKey) {
            throw new LogicException(sprintf('Webhook provider "%s" is already registered with owner config key "%s".', $provider, $existing));
        }

        $this->ownerConfigKeys[$provider] = $ownerConfigKey;
    }

    public function has(string $provider): bool
    {
        return $provider !== '' && isset($this->ownerConfigKeys[$provider]);
    }

    public function ownerConfigKeyFor(string $provider): string
    {
        if ($provider === '') {
            throw new InvalidArgumentException('A webhook provider name is required to resolve webhook ownership.');
        }

        $ownerConfigKey = $this->ownerConfigKeys[$provider] ?? null;

        if ($ownerConfigKey === null) {
            throw new LogicException(sprintf('Unknown webhook provider "%s". Register the provider with WebhookProviderRegistry before reading its webhook calls.', $provider));
        }

        return $ownerConfigKey;
    }
}
