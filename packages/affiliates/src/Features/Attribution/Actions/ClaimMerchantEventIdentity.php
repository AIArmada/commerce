<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityClaims;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityConflict;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use AIArmada\Affiliates\Features\Attribution\Models\MerchantEventIdentity;
use AIArmada\CommerceSupport\Support\OwnerContext;
use RuntimeException;

final class ClaimMerchantEventIdentity implements MerchantEventIdentityClaims
{
    public function assertOrClaim(VerifiedMerchantEvent $event): void
    {
        OwnerContext::withOwner(null, static function () use ($event): void {
            $terms = $event->identityTermsHash();
            $claim = MerchantEventIdentity::query()->firstOrCreate(
                ['identity_key' => $event->identityKey()],
                ['terms_hash' => $terms],
            );

            if (! $claim->exists) {
                throw new RuntimeException('Verified merchant event identity claim was cancelled.');
            }

            if (! hash_equals($claim->terms_hash, $terms)) {
                throw new MerchantEventIdentityConflict('Verified source event identity is already bound to different economic or attribution terms.');
            }
        });
    }

    public function assertClaimed(VerifiedMerchantEvent $event): void
    {
        OwnerContext::withOwner(null, static function () use ($event): void {
            $claim = MerchantEventIdentity::query()->where('identity_key', $event->identityKey())->first();

            if ($claim === null || ! hash_equals($claim->terms_hash, $event->identityTermsHash())) {
                throw new MerchantEventIdentityConflict('Merchant source event has not been independently claimed with these exact terms.');
            }
        });
    }
}
