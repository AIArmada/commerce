<?php

declare(strict_types=1);

namespace AIArmada\Organizations\Actions;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\Membership\Actions\ChangeMemberRoleAction;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Support\LockedMembershipSubject;
use AIArmada\Organizations\Authorization\OrganizationAuthorization;
use AIArmada\Organizations\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class ChangeOrganizationMemberRoleAction
{
    public function __construct(
        private OrganizationAuthorization $authorization,
        private ChangeMemberRoleAction $action,
    ) {}

    public function handle(Organization $organization, Model $actor, Model $member, MemberRole $role): void
    {
        LockedMembershipSubject::run($organization, function (LockedMembershipSubject $locked) use ($actor, $member, $role): void {
            $organization = $locked->subject();
            assert($organization instanceof Organization);
            $this->authorization->authorize($actor, $organization, PermissionKey::forModel(Organization::class, 'manageMembers'));

            if ($role === MemberRole::Owner) {
                throw new AuthorizationException('Use the ownership transfer workflow to assign an owner.');
            }

            $resolved = $organization->members()->whereKey($member->getKey())->first();

            if (! $member->exists || $resolved === null || ! $resolved->is($member) || ! is_a($member, $resolved::class)) {
                throw new InvalidArgumentException('The member must use the organization member model.');
            }

            $this->action->handle($locked, $resolved, $role);
        });
    }
}
