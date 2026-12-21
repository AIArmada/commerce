<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Support;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Authorization\PermissionKey;

final class AffiliateGate
{
    public static function recordOrPermission(string $ability, string $modelClass, mixed $record): bool
    {
        return $record instanceof $modelClass
            ? FilamentGate::allows($ability, $record)
            : FilamentGate::allows(PermissionKey::forModel($modelClass, $ability));
    }
}
