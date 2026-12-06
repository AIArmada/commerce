<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Contracts;

use AIArmada\CommerceSupport\Data\RecordReference;

interface ScopedAssignmentRestorationPolicy
{
    public function assertRestorable(RecordReference $actor, RecordReference $subject, string $name, bool $role): void;
}
