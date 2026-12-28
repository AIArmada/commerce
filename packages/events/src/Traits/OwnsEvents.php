<?php

declare(strict_types=1);

namespace AIArmada\Events\Traits;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Events\Data\EventVisibility;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

trait OwnsEvents
{
    /**
     * @return MorphMany<Model, $this>
     */
    public function ownedEvents(): MorphMany
    {
        $eventClass = ModelResolver::eventClass();
        $config = OwnerScopeConfigFactory::forModelClass($eventClass);

        return $this->morphMany($eventClass, 'owner', $config->ownerTypeColumn, $config->ownerIdColumn);
    }

    public function defaultEventVisibility(): string
    {
        return EventVisibility::Public->value;
    }

    public function defaultEventApprovalRequired(): bool
    {
        return false;
    }
}
