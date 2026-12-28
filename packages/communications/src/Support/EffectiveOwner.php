<?php

declare(strict_types=1);

namespace AIArmada\Communications\Support;

use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Database\Eloquent\Model;

final class EffectiveOwner
{
    public static function resolve(OwnerScopeConfig $config, ?string $message = null): ?Model
    {
        if (! $config->enabled) {
            return null;
        }

        $owner = OwnerContext::resolveConfigured($config);

        OwnerContext::assertResolvedOrExplicitGlobal($owner, $message);

        return $config->autoAssignOnCreate ? $owner : null;
    }
}
