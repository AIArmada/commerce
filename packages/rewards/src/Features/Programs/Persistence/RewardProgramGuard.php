<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Programs\Persistence;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

final class RewardProgramGuard
{
    public static function findProgramOrFail(RewardProgram | string $program): RewardProgram
    {
        $id = $program instanceof RewardProgram ? (string) $program->getKey() : $program;

        if (! OwnerScopeConfigFactory::fromConfig('rewards.owner')->enabled) {
            $plain = RewardProgram::query()->whereKey($id)->first();

            if (! $plain instanceof RewardProgram) {
                throw new InvalidArgumentException('Unknown reward program.');
            }

            return $plain;
        }

        if (RewardProgram::query()->withoutGlobalScopes()->whereKey($id)->doesntExist()) {
            throw new InvalidArgumentException('Unknown reward program.');
        }

        $resolved = OwnerWriteGuard::findOrFailForOwner(RewardProgram::class, $id, includeGlobal: true);

        assert($resolved instanceof RewardProgram);

        return $resolved;
    }

    public static function withProgramOwner(RewardProgram | string $program, callable $callback): mixed
    {
        if (! OwnerScopeConfigFactory::fromConfig('rewards.owner')->enabled) {
            return $callback();
        }

        $id = $program instanceof RewardProgram ? (string) $program->getKey() : $program;

        $resolved = RewardProgram::query()->withoutGlobalScopes()->whereKey($id)->first();

        if (! $resolved instanceof RewardProgram) {
            throw new InvalidArgumentException('Unknown reward program.');
        }

        try {
            $owner = OwnerContext::fromTypeAndIdOrFail($resolved->owner_type, $resolved->owner_id);
        } catch (ModelNotFoundException) {
            throw new InvalidArgumentException(sprintf('Reward program "%s" references a deleted owner.', $id));
        }

        return OwnerContext::withOwner($owner, $callback);
    }

    public static function assertProgramInScopeWhenExists(string $programId): void
    {
        if (RewardProgram::query()->withoutGlobalScopes()->whereKey($programId)->exists()) {
            self::findProgramOrFail($programId);
        }
    }
}
