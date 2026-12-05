<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Contracts;

interface VerifiedReferralContactReader
{
    /** @return list<string> */
    public function contacts(string $actorType, string $actorId): array;
}
