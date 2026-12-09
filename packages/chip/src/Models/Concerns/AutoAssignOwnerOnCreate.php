<?php

declare(strict_types=1);

namespace AIArmada\Chip\Models\Concerns;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;

trait AutoAssignOwnerOnCreate
{
    protected static function bootAutoAssignOwnerOnCreate(): void
    {
        static::creating(function (self $model): void {
            if (! OwnerScopeConfigFactory::fromConfig('chip.owner')->enabled) {
                return;
            }

            if (! OwnerScopeConfigFactory::fromConfig('chip.owner')->autoAssignOnCreate) {
                return;
            }

            if ($model->hasOwner()) {
                return;
            }

            $owner = OwnerContext::resolve();

            if ($owner === null) {
                return;
            }

            $model->assignOwner($owner);
        });
    }
}
