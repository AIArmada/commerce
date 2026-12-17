<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Actions;

use AIArmada\Events\Features\Venues\Models\EventFacility;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Auth\Access\AuthorizationException;
use RuntimeException;

final class GuardEventVenueDeletionAction
{
    public function handle(EventLocation | EventFacility $model): bool
    {
        if (! $model->exists) {
            return true;
        }

        $id = $model->getRawOriginal($model->getKeyName());
        $eventId = $model->getRawOriginal('event_id');

        if (! is_string($id) || $id !== $model->getKey() || ! is_string($eventId) || $eventId !== $model->event_id) {
            throw new AuthorizationException('Invalid event venue deletion identity.');
        }

        $eventClass = ModelResolver::eventClass();
        $connection = $model->getConnection();

        if ((new $eventClass)->getConnection() !== $connection || $connection->transactionLevel() === 0) {
            throw new RuntimeException('Event venue deletion requires a shared active database transaction.');
        }

        EventWriteGuard::findOrFail($eventId, lockForUpdate: true);
        $locked = $model->newQuery()->whereKey($id)->lockForUpdate()->first();

        if ($locked === null) {
            return false;
        }

        if ($locked->event_id !== $eventId) {
            throw new AuthorizationException('Event venue ownership changed before deletion.');
        }

        $model->setRawAttributes($locked->getAttributes(), true);
        $model->unsetRelations();

        return true;
    }

    public function assertIdentity(EventLocation | EventFacility $model): void
    {
        if ($model->getRawOriginal($model->getKeyName()) !== $model->getKey()
            || $model->getRawOriginal('event_id') !== $model->event_id) {
            throw new AuthorizationException('Event venue deletion identity changed during model events.');
        }
    }
}
