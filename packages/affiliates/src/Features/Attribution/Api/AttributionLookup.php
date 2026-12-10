<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use AIArmada\Affiliates\Data\AffiliateAttributionData;

interface AttributionLookup
{
    /** @return class-string */
    public function attributionModelClass(): string;

    public function affiliateIdForCookie(string $cookieValue): ?string;

    public function attached(string $identifier, string $instance): ?AffiliateAttributionData;

    public function attributionExistsForAffiliateProgram(string $attributionId, string $affiliateId, string $programId, ?string $ownerType, ?string $ownerId): bool;
}
