<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;
use AIArmada\AffiliateNetwork\Platform\LedgerSourceRef;
use AIArmada\Affiliates\Data\ExternalConversion;
use AIArmada\Affiliates\Features\Conversions\Api\AcceptedExternalConversionAuthorization;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramParticipationScope;
use InvalidArgumentException;

final readonly class AffiliateAcceptedExternalConversionAuthorization implements AcceptedExternalConversionAuthorization
{
    public function __construct(private LedgerApi $ledger, private ProgramParticipationReader $participation) {}

    public function assertAccepted(ExternalConversion $draft, AffiliateLifecycleReference $affiliate, int $connectionIdentity): void
    {
        if ($draft->source !== AffiliatesLedgerDriver::SOURCE || $draft->acceptedLegId === null || $draft->participationGrantId === null || $draft->programId === null) {
            throw new InvalidArgumentException('Delegated external posting requires an accepted commercial obligation.');
        }

        $leg = $this->ledger->lockAcceptedParticipationLeg($draft->acceptedLegId, $connectionIdentity);

        if ($leg === null || $leg->participationGrantId !== $draft->participationGrantId || $leg->participationAcceptedAt === null
            || $leg->payoutOperator !== PayoutOperator::AffiliateLedger || $leg->affiliateId !== $affiliate->id
            || $leg->affiliateId !== $draft->affiliateId || $leg->managedProgramId !== $draft->programId
            || $leg->siteId !== $draft->sourceScope || $leg->externalReference !== $draft->externalReference
            || $leg->eventType !== $draft->eventType || $leg->revenueMinor !== $draft->revenueMinor
            || $leg->payoutMinor !== $draft->commissionMinor || $leg->commissionCurrency !== $draft->currency
            || $leg->canonicalTrackingLinkId !== $draft->affiliateLinkId || $leg->canonicalPromotionCodeId !== $draft->affiliatePromotionCodeId
            || $leg->occurredAt === null || ! $leg->occurredAt->equalTo($draft->occurredAt->startOfSecond())
            || LedgerSourceRef::forLeg($leg->linkId, $leg->couponCode, $leg->offerId, $leg->siteId) !== $draft->sourceRef) {
            throw new InvalidArgumentException('External posting does not match its accepted commercial obligation.');
        }

        $this->participation->assertAccepted($draft->participationGrantId, $affiliate, $draft->programId, new ProgramParticipationScope($draft->sourceScope, $leg->offerId, $leg->payoutOperator->value), $leg->occurredAt, $leg->participationAcceptedAt, $connectionIdentity);
    }
}
