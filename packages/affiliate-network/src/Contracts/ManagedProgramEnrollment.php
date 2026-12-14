<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Contracts;

interface ManagedProgramEnrollment
{
    public function join(string $programId, string $affiliateId, ?string $merchantOwnerType, string | int | null $merchantOwnerId, int $connectionIdentity): void;
}
