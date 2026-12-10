<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Points\Persistence;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use AIArmada\Rewards\Features\Entitlements\Api\RewardAwardLockApi;
use AIArmada\Rewards\Features\Points\Models\RewardPointLot;
use AIArmada\Rewards\Features\Points\Models\RewardPointMovement;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

final class RewardPointLotScope
{
    public static function currentOwnerScope(): string
    {
        if (! OwnerScopeConfigFactory::fromConfig('rewards.owner')->enabled) {
            return OwnerScopeKey::GLOBAL;
        }

        $owner = OwnerContext::resolve();
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        return OwnerScopeKey::forOwner($owner);
    }

    public static function constrainLedgerQuery(Builder $query, string $prefix = ''): void
    {
        if (! OwnerScopeConfigFactory::fromConfig('rewards.owner')->enabled) {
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

        $query->where($ownerColumn, $ownerScope);
    }

    /** @param EloquentBuilder<RewardPointLot> $query */
    public static function constrainLedgerEloquentQuery(EloquentBuilder $query): void
    {
        if (! OwnerScopeConfigFactory::fromConfig('rewards.owner')->enabled) {
            return;
        }

        $ownerScope = self::currentOwnerScope();
        $programs = app(RewardProgramLockApi::class);

        $foreign = clone $query;
        $foreign->where(function (EloquentBuilder $scope) use ($programs, $ownerScope): void {
            $scope->where(function (EloquentBuilder $bound) use ($programs): void {
                $bound->whereIn('program_id', $programs->allProgramIds())
                    ->whereNotIn('program_id', $programs->accessibleProgramIds());
            })->orWhere(function (EloquentBuilder $unbound) use ($programs, $ownerScope): void {
                $unbound->where(fn (EloquentBuilder $missing): EloquentBuilder => $missing->whereNull('program_id')
                    ->orWhereNotIn('program_id', $programs->allProgramIds()))
                    ->where('owner_scope', '!=', $ownerScope);
            });
        });

        if ($foreign->exists()) {
            throw new AuthorizationException('Point lot belongs to a different owner scope.');
        }

        $query->where('owner_scope', $ownerScope);
    }

    /**
     * @param  iterable<RewardPointLot>  $lots
     * @param  array<string, bool>  $memo
     */
    public static function assertAccessible(iterable $lots, array &$memo = []): void
    {
        $awardIds = [];
        $programIds = [];
        $ownerScope = null;
        $ownerEnabled = OwnerScopeConfigFactory::fromConfig('rewards.owner')->enabled;

        foreach ($lots as $lot) {
            if ($ownerEnabled && $lot->owner_scope !== ($ownerScope ??= self::currentOwnerScope())) {
                throw new AuthorizationException('Point lot belongs to a different owner scope.');
            }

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

        $pending = array_values(array_filter(array_unique($programIds), static fn (string $id): bool => ! isset($memo['program:' . $id])));

        if ($pending === []) {
            return;
        }

        if (OwnerScopeConfigFactory::fromConfig('rewards.owner')->enabled
            && $programs->allProgramIds()->whereIn('id', $pending)->whereNotIn('id', $programs->accessibleProgramIds())->exists()) {
            throw new AuthorizationException('Point lot program belongs to a different owner scope.');
        }

        foreach ($pending as $programId) {
            $memo['program:' . $programId] = true;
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
