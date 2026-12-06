<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Queries;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfile;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;

final readonly class AttributionWriteGuard
{
    public function __construct(private AffiliateProfileReader $affiliates) {}

    public function affiliate(string $id, string $code, ?string $linkId): AffiliateProfile
    {
        $connection = (new AffiliateAttribution)->getConnection();
        if ($connection->transactionLevel() === 0 || $connection !== (new AffiliateLink)->getConnection()) {
            throw new LogicException('Attribution writes require the shared caller transaction.');
        }

        $profile = $this->affiliates->find($id, spl_object_id($connection));
        if ($profile === null || $profile->code !== $code) {
            throw new AuthorizationException('Affiliate identity does not match the attribution.');
        }

        if ($linkId !== null && ! AffiliateLink::query()->whereKey($linkId)->where('affiliate_id', $id)->exists()) {
            throw new AuthorizationException('Tracking link does not belong to the affiliate.');
        }

        return $profile;
    }

    public function attribution(string $id, string $affiliateId, string $affiliateCode, ?string $linkId): AffiliateAttribution
    {
        $profile = $this->affiliate($affiliateId, $affiliateCode, $linkId);
        $attribution = AffiliateAttribution::forOwner()->whereKey($id)->firstOrFail();
        if ($attribution->affiliate_id !== $affiliateId || $attribution->affiliate_code !== $affiliateCode
            || $attribution->owner_type !== $profile->reference->ownerType || $attribution->owner_id !== $profile->reference->ownerId) {
            throw new AuthorizationException('Touchpoint attribution does not belong to the affiliate.');
        }

        return $attribution;
    }
}
