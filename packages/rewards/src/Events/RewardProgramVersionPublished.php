<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Events;

use Carbon\CarbonImmutable;

final readonly class RewardProgramVersionPublished
{
    public function __construct(
        public string $versionId,
        public ?string $ownerType,
        public ?string $ownerId,
        public CarbonImmutable $occurredAt,
    ) {}
}
