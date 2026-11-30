<?php

declare(strict_types=1);

namespace AIArmada\Communications\Contracts;

interface CommunicationContextAware
{
    /** @param array<string, string> $deliveryIdsByChannel */
    public function withCommunicationContext(
        string $communicationId,
        array $deliveryIdsByChannel,
        ?string $ownerType = null,
        ?string $ownerId = null,
    ): static;
}
