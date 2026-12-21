<?php

declare(strict_types=1);

namespace AIArmada\Organizations\Actions;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\Membership\Actions\InviteMemberAction;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Support\LockedMembershipSubject;
use AIArmada\Organizations\Authorization\OrganizationAuthorization;
use AIArmada\Organizations\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

final readonly class InviteOrganizationMemberAction
{
    public function __construct(
        private OrganizationAuthorization $authorization,
        private InviteMemberAction $action,
    ) {}

    public function handle(Organization $organization, Model $actor, string $recipient, MemberRole $role, ?string $channel = null): MembershipInvitation
    {
        return LockedMembershipSubject::run($organization, function (LockedMembershipSubject $locked) use ($actor, $recipient, $role, $channel): MembershipInvitation {
            $organization = $locked->subject();
            assert($organization instanceof Organization);
            $this->authorization->authorize($actor, $organization, PermissionKey::forModel(Organization::class, 'manageMembers'));

            if ($role === MemberRole::Owner) {
                throw new AuthorizationException('Use the ownership transfer workflow to assign an owner.');
            }

            return $this->action->handle($locked, $recipient, $role, $actor, null, $channel);
        });
    }
}
