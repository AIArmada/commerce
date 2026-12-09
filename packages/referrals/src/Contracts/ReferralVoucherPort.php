<?php

declare(strict_types=1);

namespace AIArmada\Referrals\Contracts;

use AIArmada\Referrals\Data\ReferralVoucherCreation;
use AIArmada\Referrals\Data\ReferralVoucherExpiry;
use AIArmada\Referrals\Data\ReferralVoucherSnapshot;

interface ReferralVoucherPort
{
    public function creatorAvailable(): bool;

    public function expiryAvailable(): bool;

    public function connectionName(): string;

    public function findByCode(string $code, ?string $ownerType, ?string $ownerId): ?ReferralVoucherSnapshot;

    /** @param array<string, mixed> $data */
    public function create(array $data, ?string $ownerType, ?string $ownerId): ReferralVoucherCreation;

    public function expire(string $code, ?string $ownerType, ?string $ownerId): ReferralVoucherExpiry;
}
