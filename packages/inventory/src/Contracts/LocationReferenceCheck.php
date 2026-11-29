<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Contracts;

interface LocationReferenceCheck
{
    public function exists(string $locationId): bool;
}
