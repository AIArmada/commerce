<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Exceptions\CapExceededException;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantFundingMovement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantFundingReservation;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SiteRecord;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;

final readonly class ReserveConversionFunding
{
    public function __construct(
        private CatalogApi $catalog,
        private SitesApi $sites,
        private CheckOfferCaps $caps,
    ) {}

    public function execute(string $offerId, string $affiliateId, string $siteId, int $commissionMinor, int $payoutMinor, string $commissionCurrency, CarbonImmutable $occurredAt, int $connectionIdentity, ?string $legId = null): void
    {
        $offer = $this->catalog->lockOfferUnscoped($offerId, $connectionIdentity);
        $site = $this->sites->lockSiteUnscoped($siteId, $connectionIdentity);

        if ($offer === null || $offer->siteId !== $siteId || $site === null || ! $site->isVerified()) {
            throw new InvalidArgumentException('Commercial funding requires a verified merchant site and matching offer.');
        }

        if ($commissionMinor !== 0 && $site->budgetCurrency !== null && mb_strtoupper($site->budgetCurrency) !== $commissionCurrency) {
            throw new InvalidArgumentException('Commission currency does not match merchant funding currency.');
        }

        $this->caps->check($offerId, $affiliateId, $payoutMinor, $occurredAt, $commissionMinor);

        if ($commissionMinor === 0) {
            return;
        }

        if ($address = $this->newCommitmentBlockReason($siteId, $site)) {
            throw CapExceededException::forOffer($offerId, $address);
        }

        $existing = $legId === null ? null : MerchantFundingReservation::query()->withoutOwnerScope()->where('leg_id', $legId)->first();

        if ($existing !== null) {
            return;
        }

        $reference = 'reserve:' . ($legId ?? 'unlinked') . ':' . $occurredAt->toIso8601String();

        if ($site->prepaidBalanceMinor === null) {
            if ($site->exposureLimitMinor !== null) {
                $open = (int) NetworkConversionLeg::query()->withoutGlobalScopes()
                    ->where('site_id', $siteId)
                    ->where('commission_currency', $commissionCurrency)
                    ->whereIn('status', [LegStatus::Pending->value, LegStatus::Posted->value])
                    ->sum('commission_minor');

                if ($open + $commissionMinor > $site->exposureLimitMinor) {
                    throw CapExceededException::forOffer($offerId, 'merchant_exposure_limit');
                }
            }

            $this->createReservation($siteId, $legId, $commissionCurrency, $commissionMinor, $reference, $occurredAt);

            return;
        }

        if ($site->prepaidBalanceMinor < $commissionMinor) {
            throw CapExceededException::forOffer($offerId, 'site_prepaid_balance');
        }

        $balance = $this->sites->adjustPrepaidBalance($siteId, -$commissionMinor);
        $this->createReservation($siteId, $legId, $commissionCurrency, $commissionMinor, $reference, $occurredAt);
        $this->recordMovement($siteId, $commissionCurrency, 'reservation', -$commissionMinor, $balance, $legId, $reference, $occurredAt);
    }

    public function adjust(string $offerId, string $siteId, int $commissionDelta, int $payoutDelta, string $commissionCurrency, CarbonImmutable $at, int $connectionIdentity, ?string $reference = null): void
    {
        $offer = $this->catalog->lockOfferUnscoped($offerId, $connectionIdentity);
        $site = $this->sites->lockSiteUnscoped($siteId, $connectionIdentity);

        if ($offer === null || $offer->siteId !== $siteId || $site === null) {
            throw new InvalidArgumentException('Commercial adjustment requires an existing merchant site and matching offer.');
        }

        if ($commissionDelta !== 0 && $site->budgetCurrency !== null && mb_strtoupper($site->budgetCurrency) !== $commissionCurrency) {
            throw new InvalidArgumentException('Commission currency does not match merchant funding currency.');
        }

        if ($commissionDelta > 0 || $payoutDelta > 0) {
            if (! $site->isVerified()) {
                throw new InvalidArgumentException('Increasing a commercial obligation requires a verified merchant site.');
            }

            $this->caps->check($offerId, proposedPayoutMinor: $payoutDelta, at: $at, proposedCommissionMinor: $commissionDelta, adjustment: true);

            if ($site->prepaidBalanceMinor === null && $site->exposureLimitMinor !== null && $commissionDelta > 0) {
                $open = (int) NetworkConversionLeg::query()->withoutGlobalScopes()
                    ->where('site_id', $siteId)
                    ->where('commission_currency', $commissionCurrency)
                    ->whereIn('status', [LegStatus::Pending->value, LegStatus::Posted->value])
                    ->sum('commission_minor');

                if ($open + $commissionDelta > $site->exposureLimitMinor) {
                    throw CapExceededException::forOffer($offerId, 'merchant_exposure_limit');
                }
            }
        }

        if ($site->prepaidBalanceMinor === null || $commissionDelta === 0) {
            return;
        }

        if ($commissionDelta > $site->prepaidBalanceMinor) {
            throw CapExceededException::forOffer($offerId, 'site_prepaid_balance');
        }

        $balance = $this->sites->adjustPrepaidBalance($siteId, -$commissionDelta);
        $this->recordMovement($siteId, $commissionCurrency, 'adjustment', -$commissionDelta, $balance, null, $reference, $at);
    }

    public function consume(string $legId, int $connectionIdentity): void
    {
        $query = MerchantFundingReservation::query()->withoutOwnerScope();
        $connection = $query->getModel()->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() === 0) {
            throw new LogicException('Funding reservation consumption requires a shared active transaction.');
        }

        $reservation = $query->where('leg_id', $legId)->lockForUpdate()->first();

        if ($reservation === null || $reservation->status !== 'reserved') {
            return;
        }

        $this->withSiteOwner($reservation->site_id, function () use ($reservation, $legId): void {
            $reservation->forceFill(['status' => 'consumed', 'consumed_at' => CarbonImmutable::now()])->save();
            $site = $this->sites->findByIdUnscoped($reservation->site_id);
            $balance = $site?->prepaidBalanceMinor;
            $this->recordMovement($reservation->site_id, $reservation->currency, 'consumption', 0, $balance, $legId, 'consume:' . $legId, CarbonImmutable::now());
        });
    }

    public function release(string $legId, string $siteId, string $currency, int $amountMinor, CarbonImmutable $at, int $connectionIdentity): void
    {
        $query = MerchantFundingReservation::query()->withoutOwnerScope();
        $connection = $query->getModel()->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity || $connection->transactionLevel() === 0) {
            throw new LogicException('Funding reservation release requires a shared active transaction.');
        }

        $reservation = $query->where('leg_id', $legId)->lockForUpdate()->first();
        $releaseMinor = $reservation !== null && in_array($reservation->status, ['reserved', 'consumed'], true)
            ? $reservation->amount_minor
            : $amountMinor;

        if ($releaseMinor <= 0) {
            return;
        }

        $site = $this->sites->lockSiteUnscoped($siteId, $connectionIdentity);

        if ($site === null) {
            throw new InvalidArgumentException('Funding release requires an existing merchant site.');
        }

        $balance = $site->prepaidBalanceMinor;

        if ($balance !== null) {
            $balance = $this->sites->adjustPrepaidBalance($siteId, $releaseMinor);
        }

        if ($reservation !== null && in_array($reservation->status, ['reserved', 'consumed'], true)) {
            $this->withSiteOwner($siteId, fn () => $reservation->forceFill(['status' => 'released', 'released_at' => $at])->save());
        }

        $this->recordMovement($siteId, $currency, 'release', $balance === null ? 0 : $releaseMinor, $balance, $legId, 'release:' . $legId, $at);
    }

    private function createReservation(string $siteId, ?string $legId, string $currency, int $amountMinor, string $reference, CarbonImmutable $at): void
    {
        $this->withSiteOwner($siteId, function () use ($siteId, $legId, $currency, $amountMinor, $reference, $at): void {
            $reservation = MerchantFundingReservation::create([
                'site_id' => $siteId,
                'leg_id' => $legId,
                'currency' => $currency,
                'amount_minor' => $amountMinor,
                'status' => 'reserved',
                'reference' => $reference,
                'reserved_at' => $at,
            ]);

            if (! $reservation->exists) {
                throw new LogicException('Merchant funding reservation persistence was cancelled.');
            }
        });
    }

    private function recordMovement(string $siteId, string $currency, string $type, int $amountMinor, ?int $balanceAfter, ?string $legId, ?string $reference, CarbonImmutable $at): void
    {
        $this->withSiteOwner($siteId, function () use ($siteId, $currency, $type, $amountMinor, $balanceAfter, $legId, $reference, $at): void {
            $movement = MerchantFundingMovement::create([
                'site_id' => $siteId,
                'currency' => $currency,
                'type' => $type,
                'amount_minor' => $amountMinor,
                'balance_after_minor' => $balanceAfter,
                'leg_id' => $legId,
                'reference' => $reference,
                'metadata' => null,
                'occurred_at' => $at,
            ]);

            if (! $movement->exists) {
                throw new LogicException('Merchant funding movement persistence was cancelled.');
            }
        });
    }

    private function withSiteOwner(string $siteId, callable $callback): mixed
    {
        $site = $this->sites->findByIdUnscoped($siteId);

        if ($site === null) {
            throw new InvalidArgumentException('Commercial funding requires an existing merchant site.');
        }

        $owner = OwnerContext::fromTypeAndIdOrFail($site->ownerType, $site->ownerId);

        return OwnerContext::withOwner($owner, fn () => $callback());
    }

    private function newCommitmentBlockReason(string $siteId, SiteRecord $site): ?string
    {
        if ($site->hasNewCommitmentRestriction()) {
            return 'new_commitments_blocked';
        }

        if (! (bool) config('affiliate-network.funding.block_new_commitments_when_overdue', true)) {
            return null;
        }

        $overdue = MerchantStatement::query()->withoutGlobalScopes()
            ->where('site_id', $siteId)
            ->where('status', SettlementStatus::Issued->value)
            ->whereNotNull('due_at')
            ->where('due_at', '<', CarbonImmutable::now())
            ->exists();

        return $overdue ? 'merchant_overdue' : null;
    }
}
