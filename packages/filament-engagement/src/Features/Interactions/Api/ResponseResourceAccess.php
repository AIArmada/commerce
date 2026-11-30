<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Interactions\Api;

interface ResponseResourceAccess
{
    public function canViewAny(): bool;
}
