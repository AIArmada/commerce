<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Contracts;

use AIArmada\Affiliates\Data\MerchantAffiliate;
use AIArmada\CommerceSupport\Data\OwnerTableReference;

/**
 * Merchant identity seam.
 *
 * Recognizes merchant affiliates for reporting and linkage. Recognition
 * never gates enrollment: unknown ids simply resolve to null.
 */
interface MerchantIdentity
{
    public function ownerTable(): OwnerTableReference;

    public function find(string $id): ?MerchantAffiliate;

    /** Resolve only within the current owner scope. */
    public function findAccessible(string $id): ?MerchantAffiliate;

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function accessibleCodes(array $ids): array;

    /**
     * Resolve an Active affiliate id by verified contact email.
     */
    public function findIdForEmail(string $email): ?string;
}
