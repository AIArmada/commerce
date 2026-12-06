<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Support;

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerModelLookup;
use Illuminate\Database\Connection;
use PDO;

final class LazyDefaultOwnerResolver implements OwnerResolverInterface
{
    private ?User $owner = null;

    private ?Connection $connection = null;

    private ?PDO $pdo = null;

    private bool $stable = false;

    public function resolve(): ?RecordReference
    {
        return EloquentRecordReference::fromModel($this->owner());
    }

    public function owner(): User
    {
        $connection = (new User)->getConnection();
        $pdo = $connection->getPdo();
        $level = $connection->transactionLevel();

        if ($this->owner !== null && $this->stable && $this->connection === $connection && $this->pdo === $pdo && $level > 0) {
            return $this->owner;
        }

        $owner = User::query()->where('email', 'default-owner@example.com')->first();

        if ($owner === null) {
            $owner = new User;
            $owner->forceFill([
                'name' => 'Default Owner',
                'email' => 'default-owner@example.com',
                'password' => 'secret',
            ]);

            if ($this->owner !== null) {
                $owner->setAttribute($owner->getKeyName(), $this->owner->getKey());
            }

            $owner->save();

            if (app()->resolved(OwnerModelLookup::class)) {
                app(OwnerModelLookup::class)->clear();
            }
        }

        $this->owner = $owner;
        $this->connection = $connection;
        $this->pdo = $pdo;
        $this->stable = $level === 1;

        return $owner;
    }
}
