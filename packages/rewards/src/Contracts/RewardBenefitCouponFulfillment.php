<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Contracts;

use AIArmada\Rewards\Data\RewardCouponGrant;
use AIArmada\Rewards\Data\RewardCouponTerms;
use Carbon\CarbonImmutable;

/**
 * Coupon-fulfillment boundary for benefit grants.
 *
 * Only the coupon adapter needs this contract; manual handoff fulfillment,
 * consumption, and revocation never touch it. The default binding fails
 * closed: coupon-type benefits throw with a clear exception while
 * non-coupon benefits are unaffected. Hosts with a coupon/voucher system
 * bind an implementation that issues recipient-bound single-use coupons.
 */
interface RewardBenefitCouponFulfillment
{
    /**
     * Issue the coupon backing the grant, exactly once per grant key.
     * Returns the issued coupon code stored as the grant external ref.
     */
    public function issue(RewardCouponGrant $grant, RewardCouponTerms $item, CarbonImmutable $decided): string;

    /**
     * Assert canonical coupon use: the cited (or auto-resolved) usage must
     * belong to the issued coupon AND to the grant recipient. Throws when
     * no matching usage exists — issuance is never confused with use.
     *
     * @param  array<string, mixed>  $useEvidence
     */
    public function assertCanonicalUsage(RewardCouponGrant $grant, array $useEvidence): void;

    /**
     * Assert revocation is definitively allowed before a durable Revoking
     * claim is committed. A rejection must prove the coupon was not changed:
     * missing identity or canonical usage leaves the grant revocable only
     * through consumption/recovery, not revocation.
     */
    public function assertRevocable(RewardCouponGrant $grant): void;

    /**
     * Revoke the issued coupon. Throws a definitive rejection when the
     * coupon is missing or was already used, and leaves the grant claim
     * releasable; consumed value needs a recovery case, not revocation.
     */
    public function revoke(RewardCouponGrant $grant): void;
}
