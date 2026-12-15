<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityClaims;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityConflict;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedServiceAuthorization;
use AIArmada\Affiliates\Features\Attribution\Models\MerchantEventIdentity;
use AIArmada\Affiliates\Features\Attribution\Models\MerchantEventPosting;
use AIArmada\Affiliates\Features\Attribution\Models\MerchantInvoiceLine;
use AIArmada\CommerceSupport\Support\OwnerContext;
use InvalidArgumentException;
use RuntimeException;

final class ClaimMerchantEventIdentity implements MerchantEventIdentityClaims
{
    public function assertSharedTransaction(int $connectionIdentity): void
    {
        $connection = (new MerchantEventIdentity)->getConnection();
        if (spl_object_id($connection) !== $connectionIdentity || (new MerchantInvoiceLine)->getConnection() !== $connection || $connection->transactionLevel() === 0) {
            throw new RuntimeException('Merchant event allocation requires the shared acceptance transaction.');
        }
    }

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

                if ($claim->wasRecentlyCreated && $allocation !== null) {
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

    public function bindPosting(VerifiedMerchantEvent $event, string $route, int $connectionIdentity): void
    {
        $this->assertPostingTransaction($event, $route, $connectionIdentity);
        $this->assertClaimed($event);

        $existing = OwnerContext::withOwner(null, static fn (): ?MerchantEventPosting => MerchantEventPosting::query()->where('commercial_key', self::commercialKey($event))->first());

        if ($existing !== null) {
            self::assertRoute($existing, $event, $route);

            return;
        }

        $approvalHash = null;
        if ($event->requiresServiceAuthorization()) {
            $approval = app()->bound(VerifiedServiceAuthorization::class)
                ? app(VerifiedServiceAuthorization::class)->approvalReference($event, $route)
                : null;

            if ($approval === null || $approval === '' || $approval !== mb_trim($approval) || mb_strlen($approval) > 191 || preg_match('/[\x00-\x1F\x7F]/', $approval) === 1) {
                throw new MerchantEventIdentityConflict('Verified service posting requires explicit host eligibility approval.');
            }

            $approvalHash = hash('sha256', json_encode([$event->identityKey(), $event->identityTermsHash(), $route, $approval], JSON_THROW_ON_ERROR));
        }

        OwnerContext::withOwner(null, static function () use ($event, $route, $approvalHash): void {
            $posting = MerchantEventPosting::query()->firstOrCreate(
                ['commercial_key' => self::commercialKey($event)],
                ['identity_key' => $event->identityKey(), 'route' => $route, 'service_approval_hash' => $approvalHash],
            );

            self::assertRoute($posting, $event, $route);
        });
    }

    public function assertPostingRoute(VerifiedMerchantEvent $event, string $route, int $connectionIdentity): void
    {
        $this->assertPostingTransaction($event, $route, $connectionIdentity);
        $this->assertClaimed($event);

        OwnerContext::withOwner(null, static function () use ($event, $route): void {
            $posting = MerchantEventPosting::query()->where('commercial_key', self::commercialKey($event))->first();
            self::assertRoute($posting, $event, $route);
        });
    }

    private function assertPostingTransaction(VerifiedMerchantEvent $event, string $route, int $connectionIdentity): void
    {
        if ($event->localOrderId !== null || ! in_array($route, ['engine', 'network'], true)) {
            throw new InvalidArgumentException('Remote posting requires a canonical attribution route.');
        }

        $connection = (new MerchantEventIdentity)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection !== (new MerchantEventPosting)->getConnection()
            || $connection->transactionLevel() === 0) {
            throw new RuntimeException('Merchant event posting requires the shared acceptance transaction.');
        }
    }

    private static function commercialKey(VerifiedMerchantEvent $event): string
    {
        return hash('sha256', json_encode([$event->scopeReference, $event->externalReference, $event->eventType], JSON_THROW_ON_ERROR));
    }

    private static function assertRoute(?MerchantEventPosting $posting, VerifiedMerchantEvent $event, string $route): void
    {
        if ($posting === null || ! $posting->exists || $posting->identity_key !== $event->identityKey() || $posting->route !== $route
            || ($event->requiresServiceAuthorization() && $posting->service_approval_hash === null)) {
            throw new MerchantEventIdentityConflict('Verified commercial event has no matching financial posting route.');
        }
    }
}
