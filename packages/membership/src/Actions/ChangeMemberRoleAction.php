<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Support\LockedMembershipSubject;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class ChangeMemberRoleAction
{
    use AsAction;

    public function __construct(
        private AddMemberAction $addMember,
    ) {}

    public function handle(Model | LockedMembershipSubject $subject, Model $user, MemberRole $role, bool $protectOwner = false): void
    {
        $this->addMember->changeExistingRole($subject, $user, $role, $protectOwner);
    }
}
