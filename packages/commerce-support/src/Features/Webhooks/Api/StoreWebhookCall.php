<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Api;

interface StoreWebhookCall
{
    /** @param array<string, mixed> $attributes */
    public function store(string $provider, array $attributes): WebhookCallRecord;
}
