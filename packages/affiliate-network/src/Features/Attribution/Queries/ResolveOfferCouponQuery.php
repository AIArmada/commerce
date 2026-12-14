<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Attribution\Queries;

use AIArmada\AffiliateNetwork\Contracts\ManagedPromotionCodes;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use Carbon\CarbonImmutable;

final class ResolveOfferCouponQuery
{
    public function __construct(
        private readonly ManagedPromotionEligibility $managedEligibility,
        private readonly CatalogApi $catalog,
        private readonly EnrollmentApi $enrollments,
    ) {}

    public function forSite(string $siteId, string $code, ?CarbonImmutable $at = null): ?AffiliateOfferCoupon
    {
        $at ??= CarbonImmutable::now();

        $coupon = $this->findForSite($siteId, $code);

        if (! $coupon instanceof AffiliateOfferCoupon || ! $coupon->isActiveAt($at) || ! $this->managedEligibility->allows($coupon->offer_id, $coupon->affiliate_id)) {
            return null;
        }

        $offer = $this->catalog->findOfferUnscoped($coupon->offer_id);

        if ($offer === null || ! $this->enrollments->allowsPromotionUnscoped($offer, $coupon->affiliate_id)
            || $offer->managedProgramId !== $coupon->canonical_program_id || ($offer->managedProgramId !== null && ($coupon->canonical_promotion_code_id === null
            || ! app()->bound(ManagedPromotionCodes::class)
            || ! app(ManagedPromotionCodes::class)->isActive($coupon->canonical_promotion_code_id, $coupon->affiliate_id, $offer->managedProgramId, $coupon->site_id, $coupon->code, $at)))) {
            return null;
        }

        return $coupon;
    }

    public function findForSite(string $siteId, string $code): ?AffiliateOfferCoupon
    {
        return AffiliateOfferCoupon::query()->withoutGlobalScopes()
            ->where('site_id', $siteId)->where('code', mb_strtoupper(mb_trim($code)))->first();
    }
}
