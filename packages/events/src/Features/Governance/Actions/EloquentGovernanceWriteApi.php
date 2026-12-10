<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Governance\Actions;

use AIArmada\Events\Features\Governance\Api\GovernanceWriteApi;

final readonly class EloquentGovernanceWriteApi implements GovernanceWriteApi
{
    public function __construct(
        private readonly ResolveEventEscalationsAction $resolveEventEscalations,
    ) {}

    public function resolveEscalations(string $eventId): void
    {
        $this->resolveEventEscalations->handle($eventId);
    }
}
