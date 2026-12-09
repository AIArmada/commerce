<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Data;

final readonly class ReferralRewardSourceFact
{
    public function __construct(
        public string $sourceBusinessKey,
        public string $outcome,
        public bool $isAttributed,
        public bool $isClaimedIdentity,
        public bool $isValid,
        public bool $isCancelled,
        public ?string $actorId,
        public ?string $sharerId,
    ) {}
}
