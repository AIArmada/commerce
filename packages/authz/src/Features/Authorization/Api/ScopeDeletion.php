<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Api;

interface ScopeDeletion
{
    public function deleteForScopeable(string $scopeableType, string $scopeableId): void;
}
