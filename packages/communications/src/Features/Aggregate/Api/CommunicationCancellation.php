<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Aggregate\Api;

interface CommunicationCancellation
{
    public function cancel(string $communicationId, ?string $reason = null): void;
}
