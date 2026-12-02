<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Support;

use AIArmada\Authz\Features\Authorization\Models\AuthzScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final class ManagedScopeLock
{
    public static function enabled(): bool
    {
        return (bool) config('authz.scopes.enabled', false);
    }

    /** @param array<array-key, mixed> $scopes */
    public static function acquire(ConnectionInterface $connection, array $scopes): void
    {
        if (! self::tryAcquire($connection, $scopes)) {
            throw new AuthorizationException('The selected authorization scope does not exist.');
        }
    }

    /** @param array<array-key, mixed> $scopes */
    public static function tryAcquire(ConnectionInterface $connection, array $scopes): bool
    {
        if (! self::enabled()) {
            return true;
        }

        $ids = [];

        foreach ($scopes as $scope) {
            if ($scope === null) {
                continue;
            }

            if (! is_string($scope) || ! Str::isUuid($scope)) {
                return false;
            }

            $ids[] = mb_strtolower($scope);
        }

        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            return true;
        }

        $model = new AuthzScope;

        if ($model->getConnection() !== $connection) {
            throw new AuthorizationException('Authorization mutations require a shared database connection.');
        }

        $lockedIds = $model->newQuery()->whereKey($ids)->orderBy($model->getKeyName())->lockForUpdate()->pluck($model->getKeyName())->all();

        return count($lockedIds) === count($ids);
    }
}
