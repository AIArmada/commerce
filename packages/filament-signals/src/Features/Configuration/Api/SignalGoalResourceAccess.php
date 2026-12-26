<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\Api;

interface SignalGoalResourceAccess
{
    public function canCreate(): bool;

    public function createUrl(?string $propertyId): ?string;
}
