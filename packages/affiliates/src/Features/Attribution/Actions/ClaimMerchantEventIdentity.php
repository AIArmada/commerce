<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityClaims;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityConflict;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use AIArmada\Affiliates\Features\Attribution\Models\MerchantEventIdentity;
use AIArmada\Affiliates\Features\Attribution\Models\MerchantInvoiceLine;
use AIArmada\CommerceSupport\Support\OwnerContext;
use RuntimeException;

final class ClaimMerchantEventIdentity implements MerchantEventIdentityClaims
{
    public function assertOrClaim(VerifiedMerchantEvent $event): void
    {
        $event->assertAllocation();

        $connection = (new MerchantEventIdentity)->getConnection();

        if ((new MerchantInvoiceLine)->getConnection() !== $connection) {
            throw new RuntimeException('Merchant event and invoice allocation claims require a shared connection.');
        }

        OwnerContext::withOwner(null, static function () use ($event, $connection): void {
            $connection->transaction(static function () use ($event): void {
                $terms = $event->identityTermsHash();
                $allocation = $event->invoiceAllocation;
                $allocationKey = $allocation?->allocationKey($event->scopeReference);
                $line = null;

                if ($allocation !== null) {
                    $lineKey = $allocation->lineKey($event->scopeReference);
                    MerchantInvoiceLine::query()->firstOrCreate(
                        ['line_key' => $lineKey],
                        ['currency' => mb_strtoupper($event->currency), 'eligible_minor' => $allocation->lineEligibleMinor, 'claimed_minor' => 0],
                    );

                    $line = MerchantInvoiceLine::query()->where('line_key', $lineKey)->lockForUpdate()->firstOrFail();

                    if ($line->currency !== mb_strtoupper($event->currency) || $line->eligible_minor !== $allocation->lineEligibleMinor) {
                        throw new MerchantEventIdentityConflict('Verified invoice line is already bound to different eligible terms.');
                    }

                    if (MerchantEventIdentity::query()->where('allocation_key', $allocationKey)->where('identity_key', '!=', $event->identityKey())->exists()) {
                        throw new MerchantEventIdentityConflict('Verified invoice payment allocation was already claimed by another source event.');
                    }
                }

                $claim = MerchantEventIdentity::query()->firstOrCreate(
                    ['identity_key' => $event->identityKey()],
                    ['terms_hash' => $terms, 'allocation_key' => $allocationKey],
                );

                if (! $claim->exists) {
                    throw new RuntimeException('Verified merchant event identity claim was cancelled.');
                }

                if (! hash_equals($claim->terms_hash, $terms) || $claim->allocation_key !== $allocationKey) {
                    throw new MerchantEventIdentityConflict('Verified source event identity is already bound to different economic or attribution terms.');
                }

                if ($claim->wasRecentlyCreated && $allocation !== null && $line !== null) {
                    if ($allocation->eligibleMinor > $line->eligible_minor - $line->claimed_minor) {
                        throw new MerchantEventIdentityConflict('Verified invoice allocations exceed the eligible line total.');
                    }

                    if (! $line->update(['claimed_minor' => $line->claimed_minor + $allocation->eligibleMinor])) {
                        throw new RuntimeException('Verified invoice allocation persistence was cancelled.');
                    }
                }
            }, attempts: 3);
        });
    }

    public function assertClaimed(VerifiedMerchantEvent $event): void
    {
        $event->assertAllocation();

        OwnerContext::withOwner(null, static function () use ($event): void {
            $claim = MerchantEventIdentity::query()->where('identity_key', $event->identityKey())->first();

            if ($claim === null || ! hash_equals($claim->terms_hash, $event->identityTermsHash())
                || $claim->allocation_key !== $event->invoiceAllocation?->allocationKey($event->scopeReference)) {
                throw new MerchantEventIdentityConflict('Merchant source event has not been independently claimed with these exact terms.');
            }
        });
    }
}
