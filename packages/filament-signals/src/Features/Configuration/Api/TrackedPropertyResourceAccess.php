<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\Api;

interface TrackedPropertyResourceAccess
{
    public function canViewAny(): bool;
}
