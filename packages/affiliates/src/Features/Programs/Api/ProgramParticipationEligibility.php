<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Api;

final readonly class ProgramParticipationEligibility
{
    public function __construct(
        public string $grantId,
        public string $programId,
        public string $affiliateId,
        public string $programOwnerType,
        public string $programOwnerId,
        public ProgramCommissionTerms $terms,
        public MembershipRecord $membership,
        public ProgramParticipationScope $scope,
    ) {}
}
