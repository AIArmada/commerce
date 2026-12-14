<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Contracts\ManagedProgramCommission;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\OfferRecord;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SiteRecord;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRuleCalculation;
use AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class AffiliateManagedProgramCommission implements ManagedProgramCommission
{
    public function __construct(
        private ProgramReferenceReader $programs,
        private ProgramMembershipReader $memberships,
        private CommissionRuleCalculation $commissions,
    ) {}

    public function assertProgram(string $programId, SiteRecord $site, int $connectionIdentity): void
    {
        if (! $this->programs->existsForOwner($programId, $site->ownerType, $site->ownerId, $connectionIdentity)) {
            throw new InvalidArgumentException('The managed affiliate program does not belong to the merchant scope.');
        }
    }

    public function resolve(OfferRecord $offer, SiteRecord $site, string $affiliateId, int $revenueMinor, string $currency, string $eventType, CarbonImmutable $occurredAt, bool $commit, int $connectionIdentity): int
    {
        $programId = $offer->managedProgramId ?? throw new InvalidArgumentException('A managed program reference is required.');
        $this->assertProgram($programId, $site, $connectionIdentity);

        $terms = $this->programs->commissionTerms($programId, $connectionIdentity, $occurredAt);
        $membership = $this->memberships->find($affiliateId, $programId);

        if (! $terms->active || $terms->currency !== mb_strtoupper($currency)
            || $membership === null || ! $membership->active || $membership->approvedAt === null
            || CarbonImmutable::parse($membership->approvedAt)->greaterThan($occurredAt)) {
            throw new InvalidArgumentException('Managed conversion requires an active program, matching currency and approved membership.');
        }

        $context = [
            'program_id' => $programId,
            'event_type' => $eventType,
            'subject_type' => $offer->subjectType,
            'subject_key' => $offer->subjectKey,
        ];

        if ($offer->subjectType === 'product') {
            $context['product_id'] = $offer->subjectKey;
        } elseif ($offer->subjectType === 'category') {
            $context['category_id'] = $offer->subjectKey;
        }

        $result = $commit
            ? $this->commissions->calculate($affiliateId, $revenueMinor, $context, $occurredAt)
            : $this->commissions->quote($affiliateId, $revenueMinor, $context, $occurredAt);

        return $result->finalCommissionMinor;
    }
}
