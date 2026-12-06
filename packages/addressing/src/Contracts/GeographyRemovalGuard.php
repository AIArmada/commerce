<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Contracts;

interface GeographyRemovalGuard
{
    public function assertCanRemove(string $kind, string $id, int $connectionInstanceId): void;
}
