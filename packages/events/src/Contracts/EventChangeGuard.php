<?php

declare(strict_types=1);

namespace AIArmada\Events\Contracts;

interface EventChangeGuard
{
    /**
     * @param  array<string, mixed>  $changes
     */
    public function assertChangeAllowed(string $scopeType, string $scopeId, string $eventId, array $changes): void;
}
