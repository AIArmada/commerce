<?php

declare(strict_types=1);

namespace AIArmada\Events\Events;

use Carbon\CarbonImmutable;

final readonly class EventRegistrationCreated
{
    public function __construct(
        public string $registrationId,
        public string $eventId,
        public ?string $registrantType,
        public ?string $registrantId,
        public ?string $ownerType,
        public ?string $ownerId,
        public CarbonImmutable $occurredAt,
    ) {}
}
