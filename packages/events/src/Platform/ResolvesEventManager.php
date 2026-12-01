<?php

declare(strict_types=1);

namespace AIArmada\Events\Platform;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Events\Contracts\CanManageEventsFor;
use Illuminate\Database\Eloquent\Model;

trait ResolvesEventManager
{
    private function canManageEvent(mixed $user, string $ability, ?Model $event): bool
    {
        if (! $event instanceof Model) {
            return false;
        }

        if (! $this->eventOwnerScopeEnabled()) {
            return true;
        }

        $owner = $event->getRelationValue('owner');

        if (! $owner instanceof Model) {
            return false;
        }

        if ($owner instanceof CanManageEventsFor) {
            return $owner->canManageEventsFor($user, $ability, $event);
        }

        return $user instanceof Model && $this->sameModel($user, $owner);
    }

    /**
     * @param  class-string<Model>|null  $modelClass
     */
    private function canManageOwnerTarget(mixed $user, string $ability, ?Model $target, ?string $modelClass = null): bool
    {
        if (! $target instanceof Model) {
            return false;
        }

        if (! $this->eventOwnerScopeEnabled($modelClass)) {
            return true;
        }

        if ($target instanceof CanManageEventsFor) {
            return $target->canManageEventsFor($user, $ability);
        }

        return $user instanceof Model && $this->sameModel($user, $target);
    }

    /**
     * @param  class-string<Model>|null  $modelClass
     */
    private function canCreateForOwner(mixed $user, ?string $modelClass = null): bool
    {
        if (! $this->eventOwnerScopeEnabled($modelClass)) {
            return true;
        }

        $owner = OwnerContext::resolve();

        if (! $owner instanceof Model) {
            return false;
        }

        if ($owner instanceof CanManageEventsFor) {
            return $owner->canManageEventsFor($user, 'create');
        }

        return $user instanceof Model && $this->sameModel($user, $owner);
    }

    /**
     * @param  class-string<Model>|null  $modelClass
     */
    private function eventOwnerScopeEnabled(?string $modelClass = null): bool
    {
        return OwnerScopeConfigFactory::forModelClass($modelClass ?? ModelResolver::eventClass())->enabled;
    }

    private function sameModel(Model $left, Model $right): bool
    {
        return $left->getMorphClass() === $right->getMorphClass()
            && (string) $left->getKey() === (string) $right->getKey();
    }
}
