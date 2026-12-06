<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Api;

interface RegistrationDeletionPreflight
{
    public function assertEventCanBeDeleted(string $eventId): void;
}
