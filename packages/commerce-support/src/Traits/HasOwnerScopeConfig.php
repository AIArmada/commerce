<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Traits;

use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use ReflectionClass;

trait HasOwnerScopeConfig
{
    private static function readOptionalStaticProperty(string $property): mixed
    {
        $reflection = new ReflectionClass(static::class);

        if (! $reflection->hasProperty($property)) {
            return null;
        }

        $reflectedProperty = $reflection->getProperty($property);

        if (! $reflectedProperty->isStatic() || ! $reflectedProperty->isInitialized()) {
            return null;
        }

        return $reflectedProperty->getValue();
    }

    public static function ownerScopeConfig(): OwnerScopeConfig
    {
        $key = self::readOptionalStaticProperty('ownerScopeConfigKey');
        $enabled = self::readOptionalStaticProperty('ownerScopeEnabled');
        $includeGlobal = self::readOptionalStaticProperty('ownerScopeIncludeGlobal');
        $autoAssignOnCreate = self::readOptionalStaticProperty('ownerScopeAutoAssignOnCreate');
        $ownerTypeColumn = self::readOptionalStaticProperty('ownerScopeOwnerTypeColumn');
        $ownerIdColumn = self::readOptionalStaticProperty('ownerScopeOwnerIdColumn');

        return OwnerScopeConfigFactory::fromConfig(
            configKey: is_string($key) && $key !== '' ? $key : null,
            enabled: is_bool($enabled) ? $enabled : null,
            includeGlobal: is_bool($includeGlobal) ? $includeGlobal : null,
            ownerTypeColumn: is_string($ownerTypeColumn) ? $ownerTypeColumn : null,
            ownerIdColumn: is_string($ownerIdColumn) ? $ownerIdColumn : null,
            autoAssignOnCreate: is_bool($autoAssignOnCreate) ? $autoAssignOnCreate : null,
        );
    }
}
