<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Identity\Actions;

use AIArmada\Affiliates\Exceptions\SealedIdentityException;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateClaim;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateCredential;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateOwnershipCapability;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;
use SensitiveParameter;

/**
 * Claim an affiliate identity by presenting the one-time ownership
 * capability. The caller asserts authorization (consent wording and
 * collection stay host-side); a false assertion throws before any
 * proof is processed.
 *
 * Exactly one claim row ever exists per affiliate. A replay by the same
 * claimant returns the active claim; any other claimant — and any replay
 * after revocation — meets the permanent seal.
 */
final readonly class ClaimAffiliateIdentity
{
    use AsAction;

    public function handle(
        #[SensitiveParameter]
        string $capabilityVerifier,
        string $claimantType,
        string | int $claimantId,
        bool $authorizationAssertion,
    ): AffiliateClaim {
        if (mb_trim($claimantType) === '' || (string) $claimantId === '') {
            throw new InvalidArgumentException('A claimant identity is required.');
        }

        if (! $authorizationAssertion) {
            throw new InvalidArgumentException('Claim requires an explicit caller authorization assertion.');
        }

        return (new Affiliate)->getConnection()->transaction(function () use ($capabilityVerifier, $claimantType, $claimantId): AffiliateClaim {
            $verifierHash = hash('sha256', $capabilityVerifier);
            $capability = AffiliateOwnershipCapability::query()
                ->where('verifier_hash', $verifierHash)
                ->first();

            if (! $capability instanceof AffiliateOwnershipCapability) {
                throw new InvalidArgumentException('Ownership capability is invalid.');
            }

            $affiliate = Affiliate::query()->lockForUpdate()->findOrFail($capability->affiliate_id);
            $capability = AffiliateOwnershipCapability::query()->lockForUpdate()->whereKey($capability->getKey())->firstOrFail();

            if ($capability->affiliate_id !== (string) $affiliate->getKey()
                || $capability->owner_type !== $affiliate->owner_type
                || $capability->owner_id !== $affiliate->owner_id
                || ! hash_equals($capability->verifier_hash, $verifierHash)) {
                throw new InvalidArgumentException('Ownership capability does not match the locked affiliate.');
            }

            $existing = AffiliateClaim::query()
                ->where('affiliate_id', $affiliate->getKey())
                ->lockForUpdate()
                ->first();

            if ($existing instanceof AffiliateClaim) {
                if ($existing->isActive() && $existing->belongsToClaimant($claimantType, $claimantId)
                    && $existing->owner_type === $affiliate->owner_type
                    && $existing->owner_id === $affiliate->owner_id
                    && hash_equals((string) $existing->capability_verifier_hash, $capability->verifier_hash)) {
                    return $existing;
                }

                throw SealedIdentityException::forAffiliate((string) $affiliate->getKey());
            }

            if ($affiliate->identity_sealed_at !== null) {
                throw SealedIdentityException::forAffiliate((string) $affiliate->getKey());
            }

            $now = CarbonImmutable::now();

            if ($capability->revoked_at !== null || $capability->status !== 'active') {
                throw new InvalidArgumentException('Ownership capability is revoked.');
            }

            if ($capability->consumed_at !== null) {
                throw new InvalidArgumentException('Ownership capability is already consumed.');
            }

            if ($capability->expires_at !== null && ! $now->lessThan($capability->expires_at)) {
                throw new InvalidArgumentException('Ownership capability is expired.');
            }

            if (! $affiliate->forceFill(['identity_sealed_at' => $now])->save()) {
                throw new RuntimeException('Affiliate identity seal was not persisted.');
            }

            $claim = new AffiliateClaim([
                'affiliate_id' => $affiliate->getKey(),
                'owner_type' => $affiliate->owner_type,
                'owner_id' => $affiliate->owner_id,
                'claimant_type' => $claimantType,
                'claimant_id' => (string) $claimantId,
                'capability_verifier_hash' => $capability->verifier_hash,
                'status' => 'active',
                'claimed_at' => $now,
            ]);

            if (! $claim->save()) {
                throw new RuntimeException('Affiliate identity claim was not persisted.');
            }

            if (! $capability->forceFill(['status' => 'consumed', 'consumed_at' => $now])->save()) {
                throw new RuntimeException('Ownership capability consumption was not persisted.');
            }

            AffiliateCredential::query()
                ->where('affiliate_id', $affiliate->getKey())
                ->where('status', 'active')
                ->whereNull('revoked_at')
                ->update(['status' => 'revoked', 'revoked_at' => $now]);

            return $claim;
        });
    }
}
