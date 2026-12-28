<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Support;

use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardSourceFact;
use AIArmada\Rewards\Data\RewardVerificationLevel;
use AIArmada\Rewards\Queries\RewardModerationPolicyQuery;

final class RewardMilestoneEligibility
{
    /**
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $milestone
     */
    public static function violation(
        array $rules,
        array $milestone,
        RewardSourceFact $fact,
        RewardBeneficiaryRole $role,
    ): ?string {
        $eligibility = is_array($rules['eligibility'] ?? null) ? $rules['eligibility'] : [];
        $outcomes = is_array($eligibility['outcomes'] ?? null) ? $eligibility['outcomes'] : [];

        if ($outcomes !== [] && ! in_array($fact->outcome, $outcomes, true)) {
            return 'incompatible outcome is not eligible under the published version.';
        }

        $categories = is_array($eligibility['categories'] ?? null) ? $eligibility['categories'] : [];

        if ($categories !== [] && ($fact->category === null || ! in_array($fact->category, $categories, true))) {
            return 'category is not allowlisted by the published program eligibility.';
        }

        if (($eligibility['first_only'] ?? false) === true && ! $fact->isFirstTime) {
            return 'recurring evidence is excluded by the published program eligibility.';
        }

        $holds = is_array($rules['holds'] ?? null) ? $rules['holds'] : [];
        $windows = is_array($rules['windows'] ?? null) ? $rules['windows'] : [];
        $holdDays = $windows['hold_days'] ?? 0;
        $manualOutcomes = is_array($holds['manual_review_outcomes'] ?? null) ? $holds['manual_review_outcomes'] : [];

        if ((($holds['ambiguous_device'] ?? false) === true && $fact->isAmbiguousDevice)
            || (is_int($holdDays) && $holdDays > 0)
            || in_array($fact->outcome, $manualOutcomes, true)
        ) {
            return 'policy hold is required before the milestone can qualify.';
        }

        $milestoneOutcomes = is_array($milestone['outcomes'] ?? null) ? $milestone['outcomes'] : $outcomes;

        if ($milestoneOutcomes !== [] && ! in_array($fact->outcome, $milestoneOutcomes, true)) {
            return 'incompatible outcome is not eligible under the published version.';
        }

        $roles = is_array($milestone['roles'] ?? null) ? $milestone['roles'] : [];

        if ($roles !== [] && ! in_array($role->value, $roles, true)) {
            return 'contributor role is not eligible for this milestone.';
        }

        $minimum = RewardVerificationLevel::tryFrom((string) ($milestone['min_verification'] ?? $eligibility['min_verification'] ?? ''));

        if ($minimum instanceof RewardVerificationLevel
            && ! $fact->verification->satisfiesFor($minimum, $fact->outcome, RewardModerationPolicyQuery::outcomes())
        ) {
            return 'contributing fact verification is below the published minimum.';
        }

        if (($milestone['first_only'] ?? false) === true && ! $fact->isFirstTime) {
            return 'this milestone accepts first-time facts only.';
        }

        return null;
    }
}
