<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Points\Persistence;

use AIArmada\Rewards\Features\Entitlements\Api\RewardAwardLockApi;
use AIArmada\Rewards\Features\Points\Models\RewardPointLot;
use AIArmada\Rewards\Features\Points\Models\RewardPointMovement;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use InvalidArgumentException;

final class RewardPointLotScope
{
    /**
     * @param  iterable<RewardPointLot>  $lots
     * @param  array<string, bool>  $memo
     */
    public static function assertAccessible(iterable $lots, array &$memo = []): void
    {
        $awardIds = [];
        $programIds = [];

        foreach ($lots as $lot) {
            if ($lot->award_id !== null) {
                $awardIds[$lot->award_id] = true;
            }

            if ($lot->program_id !== null) {
                $programIds[$lot->program_id] = true;
            }
        }

        self::assertScopeIds(array_keys($awardIds), array_keys($programIds), $memo);
    }

    /**
     * @param  list<string>  $awardIds
     * @param  list<string>  $programIds
     * @param  array<string, bool>  $memo
     */
    public static function assertScopeIds(array $awardIds, array $programIds, array &$memo = []): void
    {
        $awards = app(RewardAwardLockApi::class);
        $programs = app(RewardProgramLockApi::class);

        $awards->assertAwardsInScopeWhenExist($awardIds);

        foreach ($programIds as $programId) {
            $key = 'program:' . $programId;

            if (isset($memo[$key])) {
                continue;
            }

            $programs->assertProgramInScopeWhenExists($programId);
            $memo[$key] = true;
        }
    }

    /** @param list<RewardPointMovement> $movements */
    public static function assertMovementLotsAccessible(array $movements): void
    {
        $ids = array_values(array_unique(array_map(
            static fn (RewardPointMovement $movement): string => $movement->lot_id,
            $movements,
        )));
        $lots = RewardPointLot::query()->whereIn('id', $ids)->get();

        if ($lots->count() !== count($ids)) {
            throw new InvalidArgumentException('Linked point lot is missing.');
        }

        self::assertAccessible($lots);
    }
}
