<?php

declare(strict_types=1);

namespace AIArmada\Communications\Platform;

use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class RecipientReferenceGuard
{
    public function resolve(Model $recipient, bool $lockForUpdate = false): Model
    {
        if (! $recipient->exists || $recipient->getKey() === null) {
            throw new InvalidArgumentException('Recipient must be persisted.');
        }

        $class = $recipient::class;

        if (method_exists($class, 'ownerScopeConfig')) {
            /** @var OwnerScopeConfig $config */
            $config = $class::ownerScopeConfig();

            if ($config->enabled) {
                if ((new $class)->getConnection() !== $recipient->getConnection()) {
                    throw new InvalidArgumentException('Recipient and canonical recipient must share a database connection.');
                }

                return OwnerWriteGuard::findOrFailForOwner($class, $recipient->getKey(), lockForUpdate: $lockForUpdate);
            }
        }

        return $recipient->newQuery()->whereKey($recipient->getKey())->when($lockForUpdate, static fn ($query) => $query->lockForUpdate())->firstOrFail();
    }
}
