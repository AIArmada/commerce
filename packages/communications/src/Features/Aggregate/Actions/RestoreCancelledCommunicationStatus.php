<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Aggregate\Actions;

use AIArmada\Communications\Enums\CommunicationStatus;
use AIArmada\Communications\Features\Aggregate\Api\CancelledCommunicationStatusRestorer;
use AIArmada\Communications\Models\Communication;

final readonly class RestoreCancelledCommunicationStatus implements CancelledCommunicationStatusRestorer
{
    public function restoreCancelled(Communication $communication): void
    {
        if ($communication->status !== CommunicationStatus::Cancelled) {
            $communication->status = CommunicationStatus::Cancelled;
            $communication->save();
        }
    }
}
