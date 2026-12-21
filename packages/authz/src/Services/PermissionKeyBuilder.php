<?php

declare(strict_types=1);

namespace AIArmada\Authz\Services;

use AIArmada\CommerceSupport\Authorization\PermissionKey;

class PermissionKeyBuilder
{
    public function build(string $subject, string $action): string
    {
        return PermissionKey::for($subject, $action);
    }

    public function getSeparator(): string
    {
        return PermissionKey::SEPARATOR;
    }
}
