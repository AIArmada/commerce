<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Persistence;

use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Entitlements\Models\RewardSourceComponentClaim;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;

final class RewardApprovalLocks
{
    public static function lockCoordinatorChain(RewardAward $pre): void
    {
        RewardSourceCoordinatorLock::acquire((string) $pre->source_business_key, $pre->component, $pre->beneficiary_role);

        if ($pre->program_id !== null) {
            app(RewardProgramLockApi::class)->lockScopedProgram((string) $pre->program_id);
        }

        RewardSourceComponentClaim::query()
            ->where('source_business_key', (string) $pre->source_business_key)
            ->where('component', $pre->component->value)
            ->where('beneficiary_role', $pre->beneficiary_role->value)
            ->orderBy('family_key')
            ->lockForUpdate()
            ->get();
    }

    public static function lockAward(string $awardId): ?RewardAward
    {
        return RewardAward::query()->whereKey($awardId)->lockForUpdate()->first();
    }
}
