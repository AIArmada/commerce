<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Api;

interface WebhookProviderRegistry
{
    public function register(string $provider, string $ownerConfigKey): void;

    public function has(string $provider): bool;

    public function ownerConfigKeyFor(string $provider): string;
}
