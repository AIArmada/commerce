<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Api;

final readonly class PassScopeData
{
    public function __construct(
        public string $id,
        public ?string $registrationType,
        public ?string $registrationId,
        public ?string $sessionId,
        public ?string $occurrenceId,
        public ?string $ticketableType,
        public ?string $ticketableId,
    ) {}
}
