<?php

declare(strict_types=1);

namespace AIArmada\Events\Platform;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class EventWriteGuard
{
    public const string OWNER_SCOPE = 'event_owner';

    public static function findOrFail(Model | int | string $event, bool $lockForUpdate = false): Model
    {
        $eventClass = ModelResolver::eventClass();
        $eventId = $event instanceof Model ? $event->getKey() : $event;

        if (! is_int($eventId) && ! is_string($eventId)) {
            throw new InvalidArgumentException(sprintf(
                'Event keys must be scalar; got %s.',
                get_debug_type($eventId),
            ));
        }

        if (self::ownerScopeDisabled($eventClass)) {
            return $eventClass::query()->when($lockForUpdate, fn ($query) => $query->lockForUpdate())->findOrFail($eventId);
        }

        return OwnerWriteGuard::findOrFailForOwner($eventClass, $eventId, lockForUpdate: $lockForUpdate);
    }

    /**
     * @param  class-string<Model>  $eventClass
     */
    private static function ownerScopeDisabled(string $eventClass): bool
    {
        return ! OwnerScopeConfigFactory::forModelClass($eventClass)->enabled;
    }
}
