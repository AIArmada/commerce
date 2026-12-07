<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Persistence;

use AIArmada\Rewards\Data\RewardBeneficiaryRole;
use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Features\Entitlements\Models\RewardSourceCoordinator;
use LogicException;

final readonly class RewardSourceCoordinatorLock
{
    public static function lockSource(string $source, bool $exclusive = false): void
    {
        $connection = (new RewardSourceCoordinator)->getConnection();

        if ($connection->transactionLevel() === 0) {
            throw new LogicException('Reward source coordination requires an active transaction.');
        }

        $connection->select(
            $exclusive
                ? 'select pg_advisory_xact_lock(hashtextextended(?, 0))'
                : 'select pg_advisory_xact_lock_shared(hashtextextended(?, 0))',
            ['rewards:source:' . $source],
            false,
        );
    }

    public static function acquire(string $source, RewardComponent $component, RewardBeneficiaryRole $role): void
    {
        self::lockSource($source);

        // The unique tuple serializes first creation. Eloquent's createOrFirst
        // fallback uses a savepoint and repeats the locked lookup after a conflict.
        RewardSourceCoordinator::query()->lockForUpdate()->firstOrCreate([
            'source_business_key' => $source,
            'component' => $component->value,
            'beneficiary_role' => $role->value,
        ]);
    }
}
