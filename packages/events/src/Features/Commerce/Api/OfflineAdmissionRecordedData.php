<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Api;

final readonly class OfflineAdmissionRecordedData
{
    public function __construct(
        public string $registrationId,
        public string $eventId,
        public string $actorType,
        public string $actorId,
        public ?string $participantType,
        public ?string $participantId,
    ) {}
}
