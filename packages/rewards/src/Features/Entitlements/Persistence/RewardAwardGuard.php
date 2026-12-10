<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Persistence;

use AIArmada\Rewards\Features\Entitlements\Models\RewardAppeal;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use InvalidArgumentException;

final class RewardAwardGuard
{
    public static function findAwardOrFail(RewardAward | string $award): RewardAward
    {
        $id = $award instanceof RewardAward ? (string) $award->getKey() : $award;

        $resolved = RewardAward::query()->whereKey($id)->first();

        if (! $resolved instanceof RewardAward) {
            throw new InvalidArgumentException('Unknown reward award.');
        }

        app(RewardProgramLockApi::class)->assertProgramInScope((string) $resolved->program_id);

        return $resolved;
    }

    public static function assertAwardInScopeWhenExists(string $awardId): void
    {
        if (RewardAward::query()->whereKey($awardId)->exists()) {
            self::findAwardOrFail($awardId);
        }
    }

    public static function assertAppealInScopeWhenExists(string $appealId): void
    {
        if (RewardAppeal::query()->whereKey($appealId)->exists()) {
            self::findAppealOrFail($appealId);
        }
    }

    public static function findAppealOrFail(RewardAppeal | string $appeal): RewardAppeal
    {
        $id = $appeal instanceof RewardAppeal ? (string) $appeal->getKey() : $appeal;

        $resolved = RewardAppeal::query()->whereKey($id)->first();

        if (! $resolved instanceof RewardAppeal) {
            throw new InvalidArgumentException('Unknown reward appeal.');
        }

        self::findAwardOrFail((string) $resolved->award_id);

        return $resolved;
    }
}
