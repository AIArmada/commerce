<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Support;

use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

final class InventoryOwnerWriteGuard
{
    /**
     * @param  array{owner_type: string|null, owner_id: int|string|null}|null  $relationOwner
     */
    public static function assertSaving(Model $model, ?array $relationOwner, string $label): void
    {
        if (! InventoryOwnerScope::isEnabled()) {
            return;
        }

        $owner = InventoryOwnerScope::resolveOwner();
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        if ($model->exists && ! InventoryOwnerScope::forMutation($model->newQuery())->whereKey($model->getKey())->exists()) {
            throw new AuthorizationException(sprintf('%s is not writable in the current owner context.', $label));
        }

        $ownerType = $model->getAttribute('owner_type');
        $ownerId = $model->getAttribute('owner_id');

        if (($ownerType === null) !== ($ownerId === null)) {
            throw new AuthorizationException(sprintf('%s has an invalid owner tuple.', $label));
        }

        if ($ownerType !== null || $ownerId !== null) {
            if ($owner === null
                || $ownerType !== $owner->getMorphClass()
                || (string) $ownerId !== (string) $owner->getKey()) {
                throw new AuthorizationException(sprintf('%s belongs to another owner context.', $label));
            }
        }

        if ($relationOwner === null) {
            return;
        }

        $relationOwnerType = $relationOwner['owner_type'];
        $relationOwnerId = $relationOwner['owner_id'];

        if (($relationOwnerType === null) !== ($relationOwnerId === null)) {
            throw new AuthorizationException(sprintf('%s references a record with an invalid owner tuple.', $label));
        }

        if ($relationOwnerType === null || $relationOwnerId === null) {
            if ($owner !== null) {
                throw new AuthorizationException(sprintf('%s cannot reference a global record from a tenant context.', $label));
            }

            return;
        }

        if ($owner === null
            || $relationOwnerType !== $owner->getMorphClass()
            || (string) $relationOwnerId !== (string) $owner->getKey()) {
            throw new AuthorizationException(sprintf('%s references a record owned by another context.', $label));
        }
    }

    public static function assertReferencedOwner(Model $referenced, string $label): void
    {
        if (! InventoryOwnerScope::isEnabled()) {
            return;
        }

        $owner = InventoryOwnerScope::resolveOwner();
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        $ownerType = $referenced->getAttribute('owner_type');
        $ownerId = $referenced->getAttribute('owner_id');

        if ($ownerType === null && $ownerId === null) {
            return;
        }

        if ($owner === null
            || $ownerType !== $owner->getMorphClass()
            || (string) $ownerId !== (string) $owner->getKey()) {
            throw new AuthorizationException(sprintf('%s belongs to another owner context.', $label));
        }
    }
}
