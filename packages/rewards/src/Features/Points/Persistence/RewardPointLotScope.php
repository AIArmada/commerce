<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Points\Persistence;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use AIArmada\Rewards\Features\Entitlements\Api\RewardAwardLockApi;
use AIArmada\Rewards\Features\Points\Models\RewardPointLot;
use AIArmada\Rewards\Features\Points\Models\RewardPointMovement;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

final class RewardPointLotScope
{
    public static function currentOwnerScope(): string
    {
        if (! config('rewards.owner.enabled', true)) {
            return OwnerScopeKey::GLOBAL;
        }

        $owner = OwnerContext::resolve();
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        return OwnerScopeKey::forOwner($owner);
    }

    public static function constrainLedgerQuery(Builder $query, string $prefix = ''): void
    {
        if (! config('rewards.owner.enabled', true)) {
            return;
        }

        $ownerScope = self::currentOwnerScope();
        $programs = app(RewardProgramLockApi::class);
        $programColumn = $prefix . 'program_id';
        $ownerColumn = $prefix . 'owner_scope';

        $foreign = clone $query;
        $foreign->where(function (Builder $scope) use ($programs, $programColumn, $ownerColumn, $ownerScope): void {
            $scope->where(function (Builder $bound) use ($programs, $programColumn): void {
                $bound->whereIn($programColumn, $programs->allProgramIds())
                    ->whereNotIn($programColumn, $programs->accessibleProgramIds());
            })->orWhere(function (Builder $unbound) use ($programs, $programColumn, $ownerColumn, $ownerScope): void {
                $unbound->where(fn (Builder $missing) => $missing->whereNull($programColumn)
                    ->orWhereNotIn($programColumn, $programs->allProgramIds()))
                    ->where($ownerColumn, '!=', $ownerScope);
            });
        });

        if ($foreign->exists()) {
            throw new AuthorizationException('Point lot belongs to a different owner scope.');
        }

        $query->where(function (Builder $scope) use ($programs, $programColumn, $ownerColumn, $ownerScope): void {
            $scope->whereIn($programColumn, $programs->accessibleProgramIds())
                ->orWhere(function (Builder $unbound) use ($programs, $programColumn, $ownerColumn, $ownerScope): void {
                    $unbound->where(fn (Builder $missing) => $missing->whereNull($programColumn)
                        ->orWhereNotIn($programColumn, $programs->allProgramIds()))
                        ->where($ownerColumn, $ownerScope);
                });
        });
    }

    /**
     * @param  iterable<RewardPointLot>  $lots
     * @param  array<string, bool>  $memo
     */
    public static function assertAccessible(iterable $lots, array &$memo = []): void
    {
        $awardIds = [];
        $programIds = [];
        $foreignProgramIds = [];
        $ownerScope = null;
        $ownerEnabled = config('rewards.owner.enabled', true);

        foreach ($lots as $lot) {
            if ($ownerEnabled && $lot->owner_scope !== ($ownerScope ??= self::currentOwnerScope())) {
                if ($lot->program_id === null) {
                    throw new AuthorizationException('Point lot belongs to a different owner scope.');
                }

                $foreignProgramIds[$lot->program_id] = true;
            }

            if ($lot->award_id !== null) {
                $awardIds[$lot->award_id] = true;
            }

            if ($lot->program_id !== null) {
                $programIds[$lot->program_id] = true;
            }
        }

        if ($foreignProgramIds !== []) {
            $existing = app(RewardProgramLockApi::class)->allProgramIds()
                ->whereIn('id', array_keys($foreignProgramIds))
                ->count();

            if ($existing !== count($foreignProgramIds)) {
                throw new AuthorizationException('Point lot belongs to a different owner scope.');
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
