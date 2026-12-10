<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Governance\Api;

interface GovernanceWriteApi
{
    public function resolveEscalations(string $eventId): void;
}
