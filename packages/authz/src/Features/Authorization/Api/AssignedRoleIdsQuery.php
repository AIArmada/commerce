<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Authorization\Api;

use AIArmada\CommerceSupport\Data\RecordReference;

interface AssignedRoleIdsQuery
{
    /**
     * @return list<string>
     */
    public function forRecord(RecordReference $record, string $guard, bool $restrictToCurrentTeam): array;
}
