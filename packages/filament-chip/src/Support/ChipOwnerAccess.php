<?php

declare(strict_types=1);

namespace AIArmada\FilamentChip\Support;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;

final class ChipOwnerAccess
{
    public static function hasContext(): bool
    {
        return ! OwnerScopeConfigFactory::fromConfig('chip.owner')->enabled
            || OwnerContext::resolve() !== null
            || OwnerContext::isExplicitGlobal();
    }
}
