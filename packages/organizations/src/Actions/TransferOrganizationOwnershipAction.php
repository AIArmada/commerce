<?php

declare(strict_types=1);

namespace AIArmada\Organizations\Actions;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\Membership\Actions\TransferOwnershipAction;
use AIArmada\Membership\Support\LockedMembershipSubject;
use AIArmada\Organizations\Authorization\OrganizationAuthorization;
use AIArmada\Organizations\Extensions\OrganizationLifecycleHook;
use AIArmada\Organizations\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsAction;

final class TransferOrganizationOwnershipAction
{
    use AsAction;

    public function __construct(
        private readonly OrganizationAuthorization $authorization,
        private readonly OrganizationLifecycleHook $lifecycleHook,
        private readonly TransferOwnershipAction $transferOwnership,
    ) {}

    public function handle(Organization $organization, Model $actor, Model $newOwner): Organization
    {
        return LockedMembershipSubject::run($organization, function (LockedMembershipSubject $locked) use ($actor, $newOwner): Organization {
            $organization = $locked->subject();
            assert($organization instanceof Organization);
            $this->authorization->authorize($actor, $organization, PermissionKey::forModel(Organization::class, 'transferOwnership'));
            $this->transferOwnership->handle($locked, $actor, $newOwner);

            if (! $actor->is($newOwner)) {
                $organization->getConnection()->afterCommit(fn () => $this->lifecycleHook->ownershipTransferred($organization, $actor, $newOwner, $actor));
            }

            return $organization;
        });
    }
}
