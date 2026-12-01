<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Support;

use AIArmada\CommerceSupport\Data\OwnerJobContext;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerJobContextMapper;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use InvalidArgumentException;

final class RewardSourceJobScope
{
    public static function capture(bool $systemEnumeration): OwnerJobContext
    {
        $owner = OwnerContext::resolve();

        if ($systemEnumeration) {
            if ($owner !== null) {
                throw new InvalidArgumentException('System reward enumeration cannot run under a tenant owner.');
            }

            return OwnerJobContext::explicitGlobal();
        }

        if ($owner !== null) {
            return OwnerJobContextMapper::fromModel($owner);
        }

        if (OwnerScopeConfigFactory::fromConfig('rewards.owner')->enabled) {
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
        }

        return OwnerJobContext::explicitGlobal();
    }

    public static function run(OwnerJobContext $context, callable $callback): void
    {
        $owner = OwnerJobContextMapper::resolve($context);

        if ($owner === null && ! $context->isExplicitGlobal()) {
            throw new InvalidArgumentException('Reward jobs require a persisted owner or explicit global context.');
        }

        OwnerContext::withOwner($owner, $callback);
    }

    public static function assertScope(bool $systemEnumeration): void
    {
        if (! OwnerScopeConfigFactory::fromConfig('rewards.owner')->enabled) {
            return;
        }

        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve());

        if ($systemEnumeration && ! OwnerContext::isExplicitGlobal()) {
            throw new InvalidArgumentException('System reward enumeration requires explicit global context.');
        }
    }

    public static function key(OwnerJobContext $context, bool $systemEnumeration): string
    {
        return hash('sha256', serialize([$context->ownerType, $context->ownerId, $context->ownerIsGlobal, $systemEnumeration]));
    }
}
