<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Queries;

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Data\ApplicationStatus;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\ApproveApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\DeleteOfferEnrollments;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\InviteAffiliateToOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\RejectApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\RevokeApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\RevokeOfferDeal;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\RevokeOfferInvitation;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\UpsertOfferDeal;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\ApplicationRecord;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\DealRateOverride;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\InvitationRecord;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\RecentApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferDeal;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferInvitation;
use AIArmada\AffiliateNetwork\Platform\ScopesByBelongsToOwner;
use Carbon\CarbonImmutable;

final class EloquentEnrollmentApi implements EnrollmentApi
{
    public function __construct(
        private readonly ApplicationStatusQuery $query,
        private readonly DeleteOfferEnrollments $deleteOfferEnrollments,
        private readonly CatalogApi $catalog,
        private readonly AffiliateIdentityResolver $identities,
        private readonly ApproveApplication $approveApplication,
        private readonly RejectApplication $rejectApplication,
        private readonly RevokeApplication $revokeApplication,
        private readonly InviteAffiliateToOffer $inviteAffiliateToOffer,
        private readonly RevokeOfferInvitation $revokeOfferInvitation,
        private readonly UpsertOfferDeal $upsertOfferDeal,
        private readonly RevokeOfferDeal $revokeOfferDeal,
    ) {}

    public function isApprovedForOffer(string $offerId, string $affiliateId): bool
    {
        return $this->query->isApprovedForOffer($offerId, $affiliateId);
    }

    public function isApprovedForOfferUnscoped(string $offerId, string $affiliateId): bool
    {
        return $this->query->isApprovedForOfferUnscoped($offerId, $affiliateId);
    }

    public function hasAppliedForOffer(string $offerId, string $affiliateId): bool
    {
        return $this->query->hasAppliedForOffer($offerId, $affiliateId);
    }

    public function applicationStatusForOffer(string $offerId, string $affiliateId): ?ApplicationStatus
    {
        return $this->query->applicationStatusForOffer($offerId, $affiliateId);
    }

    public function applicationStatusMap(string $affiliateId, array $offerIds): array
    {
        return $this->query->applicationStatusMap($affiliateId, $offerIds);
    }

    public function approvedOfferIds(string $affiliateId, int $limit = 500): array
    {
        return $this->query->approvedOfferIds($affiliateId, $limit);
    }

    public function activeDealFor(string $offerId, string $affiliateId, ?CarbonImmutable $at = null): ?DealRateOverride
    {
        return $this->query->activeDealFor($offerId, $affiliateId, $at);
    }

    public function deleteForOffer(string $offerId): void
    {
        $this->deleteOfferEnrollments->execute($offerId);
    }

    public function averageApprovalHoursForOffer(string $offerId, CarbonImmutable $since): ?float
    {
        return $this->query->averageApprovalHoursForOffer($offerId, $since);
    }

    public function countPendingApplicationsUnscoped(): int
    {
        return AffiliateOfferApplication::withoutGlobalScope(ScopesByBelongsToOwner::class)->where('status', ApplicationStatus::Pending)->count();
    }

    public function recentPendingApplications(int $limit = 5): array
    {
        $applications = AffiliateOfferApplication::query()
            ->where('status', ApplicationStatus::Pending)
            ->latest('created_at')
            ->orderBy('id')
            ->limit(max(1, min(100, $limit)))
            ->get(['id', 'offer_id', 'affiliate_id', 'created_at']);

        $offers = $this->catalog->offerNamesUnscoped(array_values($applications->pluck('offer_id')->map(static fn ($id): string => (string) $id)->unique()->all()));
        $affiliates = $this->identities->accessibleCodes(array_values($applications->pluck('affiliate_id')->map(static fn ($id): string => (string) $id)->unique()->all()));
        $result = [];

        foreach ($applications as $application) {
            $offerId = (string) $application->offer_id;
            $affiliateId = (string) $application->affiliate_id;

            $result[] = new RecentApplication(
                (string) $application->getKey(),
                $offers[$offerId] ?? null,
                $affiliates[$affiliateId] ?? null,
                $application->created_at,
            );
        }

        return $result;
    }

    public function applicationModelClass(): string
    {
        return AffiliateOfferApplication::class;
    }

    public function countPendingApplications(): int
    {
        return AffiliateOfferApplication::query()->where('status', ApplicationStatus::Pending)->count();
    }

    public function approveApplication(string $applicationId, ?string $reviewedBy = null): ApplicationRecord
    {
        return $this->approveApplication->execute($this->application($applicationId), $reviewedBy)->toRecord();
    }

    public function rejectApplication(string $applicationId, string $reason, ?string $reviewedBy = null): ApplicationRecord
    {
        return $this->rejectApplication->execute($this->application($applicationId), $reason, $reviewedBy)->toRecord();
    }

    public function revokeApplication(string $applicationId, string $reason, ?string $reviewedBy = null): ApplicationRecord
    {
        return $this->revokeApplication->execute($this->application($applicationId), $reason, $reviewedBy)->toRecord();
    }

    public function inviteAffiliateToOffer(
        string $offerId,
        ?string $affiliateId = null,
        ?string $invitedBy = null,
        ?CarbonImmutable $expiresAt = null,
        bool $autoApprove = true,
        array $metadata = [],
    ): InvitationRecord {
        return $this->inviteAffiliateToOffer->execute($offerId, $affiliateId, $invitedBy, $expiresAt, $autoApprove, $metadata)->toRecord();
    }

    public function revokeOfferInvitation(string $invitationId): InvitationRecord
    {
        $invitation = AffiliateOfferInvitation::query()
            ->withoutGlobalScope(ScopesByBelongsToOwner::class)
            ->findOrFail($invitationId);

        return $this->revokeOfferInvitation->execute($invitation)->toRecord();
    }

    public function upsertOfferDeal(string $offerId, string $affiliateId, array $data): DealRateOverride
    {
        return $this->upsertOfferDeal->execute($offerId, $affiliateId, $data)->toOverride();
    }

    public function revokeOfferDeal(string $dealId): DealRateOverride
    {
        $deal = AffiliateOfferDeal::query()
            ->withoutGlobalScope(ScopesByBelongsToOwner::class)
            ->findOrFail($dealId);

        return $this->revokeOfferDeal->execute($deal)->toOverride();
    }

    private function application(string $applicationId): AffiliateOfferApplication
    {
        return AffiliateOfferApplication::query()->findOrFail($applicationId);
    }
}
