<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Queries;

use AIArmada\CommerceSupport\Features\Webhooks\Api\DecideWebhookProfile;

final readonly class AlwaysProcessWebhooks implements DecideWebhookProfile
{
    /** @param array<string, mixed> $payload */
    public function shouldProcess(array $payload): bool
    {
        return true;
    }
}
