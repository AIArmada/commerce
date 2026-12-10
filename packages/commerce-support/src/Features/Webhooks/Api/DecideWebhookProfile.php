<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Api;

interface DecideWebhookProfile
{
    /** @param array<string, mixed> $payload */
    public function shouldProcess(array $payload): bool;
}
