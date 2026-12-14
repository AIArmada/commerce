<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\Actions;

use AIArmada\AffiliateNetwork\Contracts\ManagedProgramCommission;
use AIArmada\AffiliateNetwork\Contracts\ManagedPromotionCodes;
use AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Platform\AffiliateProfileGuard;
use Carbon\CarbonImmutable;
use RuntimeException;

final class AssignOfferCoupon
{
    public function __construct(
        private readonly CatalogApi $catalog,
        private readonly SitesApi $sites,
        private readonly EnrollmentApi $enrollments,
        private readonly AffiliateProfileGuard $affiliateProfileGuard,
    ) {}

    /** @param array<string, mixed>|null $metadata */
    public function execute(
        string $offerId,
        string $affiliateId,
        string $code,
        ?CarbonImmutable $startsAt = null,
        ?CarbonImmutable $endsAt = null,
        ?array $metadata = null,
    ): AffiliateOfferCoupon {
        $this->affiliateProfileGuard->assertCanWriteFor($affiliateId);

        $normalized = mb_strtoupper(mb_trim($code));

        if (preg_match('/^[A-Z0-9_-]{1,64}$/', $normalized) !== 1) {
            throw new RuntimeException('Coupon codes must be alphanumeric with hyphens or underscores, at most 64 characters.');
        }

        $offer = $this->catalog->findOfferUnscoped($offerId);

        if (! $offer instanceof OfferRecord || ! $offer->isActiveAt(CarbonImmutable::now())) {
            throw new RuntimeException('Coupons can only be assigned to active offers.');
        }

        if (! $this->sites->isVerified($offer->siteId)) {
            throw new RuntimeException('Coupons can only be assigned for verified sites.');
        }

        if (! $this->enrollments->allowsPromotionUnscoped($offer, $affiliateId)) {
            throw new RuntimeException('Affiliate is not approved for this offer.');
        }

        $connection = (new AffiliateOfferCoupon)->getConnection();

        return $connection->transaction(function () use ($offer, $affiliateId, $normalized, $startsAt, $endsAt, $metadata, $connection): AffiliateOfferCoupon {
            $this->affiliateProfileGuard->lockForWrite($affiliateId, spl_object_id($connection));

            $lockedOffer = $this->catalog->lockOfferUnscoped($offer->id, spl_object_id($connection));
            $lockedSite = $this->sites->lockSiteUnscoped($offer->siteId, spl_object_id($connection));

            if ($lockedOffer === null || $lockedSite === null || ! $lockedSite->isVerified()
                || $lockedOffer->siteId !== $lockedSite->id || $lockedOffer->managedProgramId !== $offer->managedProgramId
                || ! $lockedOffer->isActiveAt(CarbonImmutable::now())) {
                throw new RuntimeException('Promotion offer or site changed during issuance.');
            }

            if (! $this->enrollments->allowsPromotionUnscoped($lockedOffer, $affiliateId, spl_object_id($connection))) {
                throw new RuntimeException('Affiliate is not approved for this offer.');
            }

            $offer = $lockedOffer;
            $canonicalPromotionCodeId = null;
            $canonicalProgramId = null;

            if ($offer->managedProgramId !== null) {
                if (! app()->bound(ManagedProgramCommission::class) || ! app()->bound(ManagedPromotionCodes::class)) {
                    throw AffiliatesNotInstalled::forFeature('managed promotion');
                }

                app(ManagedProgramCommission::class)->assertEligible($offer->managedProgramId, $lockedSite->ownerType, $lockedSite->ownerId, $affiliateId, $offer->currency, CarbonImmutable::now(), spl_object_id($connection));
                $canonicalProgramId = $offer->managedProgramId;
                $canonicalPromotionCodeId = app(ManagedPromotionCodes::class)->issue($affiliateId, $canonicalProgramId, $offer->siteId, $normalized, $startsAt, $endsAt, spl_object_id($connection));
            }

            $exists = AffiliateOfferCoupon::query()
                ->withoutGlobalScopes()
                ->where('site_id', $offer->siteId)
                ->where('code', $normalized)
                ->exists();

            if ($exists) {
                throw new RuntimeException('Coupon code is already assigned for this site.');
            }

            return AffiliateOfferCoupon::create([
                'offer_id' => $offer->id,
                'site_id' => $offer->siteId,
                'affiliate_id' => $affiliateId,
                'code' => $normalized,
                'canonical_promotion_code_id' => $canonicalPromotionCodeId,
                'canonical_program_id' => $canonicalProgramId,
                'is_active' => true,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'metadata' => $metadata,
            ]);
        });
    }
}
