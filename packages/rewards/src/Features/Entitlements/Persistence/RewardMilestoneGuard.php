<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Persistence;

use AIArmada\Rewards\Features\Entitlements\Models\RewardMilestoneContribution;
use AIArmada\Rewards\Features\Entitlements\Models\RewardMilestoneCycle;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use InvalidArgumentException;

final class RewardMilestoneGuard
{
    /**
     * Resolve the contribution and prove its cycle's program is in the
     * current owner scope. A cycle without a program throws — a
     * program-less contribution must fail closed, never resolve against
     * whatever ambient scope happens to exist.
     */
    public static function findOrFail(RewardMilestoneContribution | string $contribution): RewardMilestoneContribution
    {
        $id = $contribution instanceof RewardMilestoneContribution ? (string) $contribution->getKey() : $contribution;

        $resolved = RewardMilestoneContribution::query()->whereKey($id)->first();

        if (! $resolved instanceof RewardMilestoneContribution) {
            throw new InvalidArgumentException('Unknown reward milestone contribution.');
        }

        $cycle = $resolved->getRelationValue('cycle');
        $programId = $cycle instanceof RewardMilestoneCycle ? $cycle->program_id : null;

        if ($programId === null) {
            throw new InvalidArgumentException('Milestone contribution references no program.');
        }

        app(RewardProgramLockApi::class)->assertProgramInScope((string) $programId);

        return $resolved;
    }
}
