<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Actions;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Spatie\Permission\PermissionRegistrar;

final readonly class ForgetCachedPermissions
{
    public function __construct(private PermissionRegistrar $registrar) {}

    public function execute(ConnectionInterface $connection): void
    {
        $flush = function () use ($connection): void {
            $storeName = config('permission.cache.store', 'default');

            if ($storeName === 'default') {
                $storeName = config('cache.default');
            }

            $table = is_string($storeName) ? config("cache.stores.{$storeName}.table") : null;

            if ($connection instanceof Connection && is_string($table) && ! $connection->getSchemaBuilder()->hasTable($table)) {
                return;
            }

            $this->registrar->forgetCachedPermissions();
        };

        if ($connection->transactionLevel() > 0) {
            $connection->transaction($flush);
        } else {
            $flush();
        }
    }
}
