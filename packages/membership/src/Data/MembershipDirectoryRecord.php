<?php

declare(strict_types=1);

namespace AIArmada\Membership\Data;

final readonly class MembershipDirectoryRecord
{
    public function __construct(
        public MembershipIdentity $subject,
        public string $memberId,
        public string $role,
    ) {}
}
