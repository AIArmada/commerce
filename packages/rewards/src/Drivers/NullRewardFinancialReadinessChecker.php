<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Drivers;

use AIArmada\Rewards\Contracts\RewardFinancialReadinessChecker;
use AIArmada\Rewards\Data\RewardAwardSnapshot;
use AIArmada\Rewards\Data\RewardFinancialReadinessAssessment;

final class NullRewardFinancialReadinessChecker implements RewardFinancialReadinessChecker
{
    public function canApproveFinancial(RewardAwardSnapshot $award): RewardFinancialReadinessAssessment
    {
        return new RewardFinancialReadinessAssessment(
            ready: false,
            blockers: [
                'funding-adapter-missing',
                'payee-verification-missing',
                'fulfillment-adapter-missing',
            ],
            notes: ['Null checker: no budget, payee, or fulfillment backing exists in this slice; the award stays a held candidate.'],
        );
    }

    public function canFulfillFinancial(RewardAwardSnapshot $award): RewardFinancialReadinessAssessment
    {
        return new RewardFinancialReadinessAssessment(
            ready: false,
            blockers: [
                'funding-adapter-missing',
                'payee-verification-missing',
                'fulfillment-adapter-missing',
                'financial-fulfillment-is-wp6-scope',
            ],
            notes: ['Null checker: cash/benefit fulfillment is never marked in this slice.'],
        );
    }
}
