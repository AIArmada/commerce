<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Api;

interface WebhookRetries
{
    /** @param array<int, int> $schedule */
    public function claim(string $provider, int $id, ?WebhookOwnerTuple $owner, array $schedule, int $staleMinutes): ?WebhookRetryClaim;

    /** @param array<string, scalar|null> $extensionAttributes */
    public function finish(WebhookRetryClaim $claim, ?string $errorClass, ?string $message, array $extensionAttributes = []): bool;
}
