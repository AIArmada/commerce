<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Aggregate\Api;

use AIArmada\Communications\Models\Communication;

interface CommunicationCancellation
{
    public function cancel(string $communicationId, ?string $reason = null): void;

    /** Restore cancellation status on the caller's locked communication, without redispatching cancellation. */
    public function restoreCancelledStatus(Communication $communication): void;
}
