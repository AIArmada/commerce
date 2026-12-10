<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Api;

interface UnlinkWebhookOrder
{
    public function handle(string $provider, string $orderId, WebhookOwnerTuple $owner): int;
}
