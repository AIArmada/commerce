<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Api;

use AIArmada\AffiliateNetwork\Data\MerchantStatementSummary;
use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use Carbon\CarbonImmutable;

interface LedgerApi
{
    public function isOfferCapped(string $offerId, ?string $affiliateId = null, int $proposedPayoutMinor = 0): ?string;

    public function findLegByIdempotencyKeyUnscoped(string $idempotencyKey): ?NetworkLegSnapshot;

    public function findLegByLinkOrCouponUnscoped(
        ?string $linkId,
        ?string $couponCode,
        string $externalReference,
        string $eventType = 'purchase',
        ?string $siteId = null,
        ?string $offerId = null,
    ): ?NetworkLegSnapshot;

    /**
     * @param  array<int, string>  $offerIds
     * @return array<string, array{conversions: int, reversed: int, revenue_minor: int, payout_minor: int}>
     */
    public function offerConversionMetrics(array $offerIds, CarbonImmutable $since): array;

    public function countPendingLegsUnscoped(): int;

    public function countIssuedStatementsUnscoped(): int;

    public function merchantStatementModelClass(): string;

    public function countPendingLegs(): int;

    public function countIssuedStatements(): int;

    public function generateMerchantStatement(
        string $siteId,
        string $currency,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
    ): MerchantStatementSummary;

    public function issueMerchantStatement(string $statementId): MerchantStatementSummary;

    public function markMerchantStatementPaid(string $statementId, ?string $paymentReference = null): MerchantStatementSummary;

    public function voidMerchantStatement(string $statementId): MerchantStatementSummary;

    public function adjustConversionLeg(
        string $legId,
        string $adjustmentReference,
        ?int $deltaRevenueMinor,
        string $reason,
        ?int $newRevenueMinor = null,
    ): NetworkLegSnapshot;

    public function reverseConversionLeg(string $legId, string $reason): NetworkLegSnapshot;

    public function lockMaturedLegs(?CarbonImmutable $asOf = null): void;

    /**
     * @return array{link_id: string, match: bool, network: array{conversions: int, revenue_minor: int, currency: string|null}, legs: array{total: int, posted: int, provisional: int, superseded: int, reversed: int}, differences: list<string>}
     */
    public function reconcileLink(string $linkId): array;

    /**
     * @return array{offer_id: string, match: bool, links: int, matched_links: int, differences: array<string, list<string>>}
     */
    public function reconcileOffer(string $offerId): array;
}
