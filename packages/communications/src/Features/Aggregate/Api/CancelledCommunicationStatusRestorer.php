<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Aggregate\Api;

use AIArmada\Communications\Models\Communication;

interface CancelledCommunicationStatusRestorer
{
    public function restoreCancelled(Communication $communication): void;
}
