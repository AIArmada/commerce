<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Programs\Api;

use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use Closure;
use Illuminate\Database\Eloquent\Builder;

interface RewardProgramLockApi
{
    public function assertProgramInScope(string $programId): void;

    /** @return Builder<RewardProgram> */
    public function accessibleProgramIds(): Builder;

    /** @return Builder<RewardProgram> */
    public function allProgramIds(): Builder;

    /** Subquery scope selecting ids of programs accessible to the current owner (global programs included). */
    public function accessibleProgramScope(): Closure;

    /** Subquery scope selecting ids of every program, regardless of owner. */
    public function allProgramScope(): Closure;

    /**
     * Whether no existing program among the given ids is outside accessible scope.
     * Unknown program ids are ignored.
     *
     * @param  string|iterable<string>  $programIds
     */
    public function isProgramAccessible(string | iterable $programIds): bool;

    public function connectionName(): string;

    public function assertProgramInScopeWhenExists(string $programId): void;

    /** Run system work under the program's owner, restoring the previous context. */
    public function withProgramOwner(string $programId, callable $callback): mixed;

    /** Resolve an existing program for system enumeration; missing references retain the current context. */
    public function withProgramOwnerWhenExists(string $programId, callable $callback): mixed;

    /** Acquire the scoped program row lock within the caller's transaction. */
    public function lockScopedProgram(string $programId): void;

    public function findPolicy(string $programId, string $versionId): ?RewardPolicySnapshot;

    /** A locking read requires the caller's transaction. */
    public function readProgram(string $programId, bool $lock = false): RewardProgramSnapshot;

    public function effectivePolicy(string $programId, string $at): ?RewardPolicySnapshot;

    /** @return list<array{program: RewardProgramSnapshot, policy: RewardPolicySnapshot}> */
    public function activePolicies(string $at, bool $systemEnumeration = false): array;
}
