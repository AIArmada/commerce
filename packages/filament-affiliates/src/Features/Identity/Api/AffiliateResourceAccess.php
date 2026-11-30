<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Identity\Api;

interface AffiliateResourceAccess
{
    public function canViewAny(): bool;
}
