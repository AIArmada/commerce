<?php

declare(strict_types=1);

namespace AIArmada\Organizations\Actions;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\Membership\Actions\RemoveMemberAction;
use AIArmada\Membership\Support\LockedMembershipSubject;
use AIArmada\Organizations\Authorization\OrganizationAuthorization;
use AIArmada\Organizations\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class RemoveOrganizationMemberAction
{
    public function __construct(
        private OrganizationAuthorization $authorization,
        private RemoveMemberAction $action,
    ) {}

    public function handle(Organization $organization, Model $actor, Model $member): void
    {
        LockedMembershipSubject::run($organization, function (LockedMembershipSubject $locked) use ($actor, $member): void {
            $organization = $locked->subject();
            assert($organization instanceof Organization);
            $this->authorization->authorize($actor, $organization, PermissionKey::forModel(Organization::class, 'manageMembers'));

            $resolved = $organization->members()->whereKey($member->getKey())->first();

            if (! $member->exists || $resolved === null || ! $resolved->is($member) || ! is_a($member, $resolved::class)) {
                throw new InvalidArgumentException('The member must use the organization member model.');
            }

            $this->action->handle($locked, $resolved);
        });
    }
}
