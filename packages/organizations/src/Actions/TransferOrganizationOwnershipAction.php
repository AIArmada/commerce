<?php

declare(strict_types=1);

namespace AIArmada\Organizations\Actions;

use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Actions\SyncMembershipRolesAction;
use AIArmada\Organizations\Authorization\OrganizationAuthorization;
use AIArmada\Organizations\Extensions\OrganizationLifecycleHook;
use AIArmada\Organizations\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class TransferOrganizationOwnershipAction
{
    use AsAction;

    public function __construct(
        private readonly OrganizationAuthorization $authorization,
        private readonly OrganizationLifecycleHook $lifecycleHook,
        private readonly SyncMembershipRolesAction $roleSync,
    ) {}

    public function handle(Organization $organization, Model $actor, Model $newOwner): Organization
    {
        return $organization->getConnection()->transaction(function () use ($actor, $newOwner, $organization): Organization {
            $organization = $organization->newQuery()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
            $this->authorization->authorize($actor, $organization, 'organization.transfer-ownership');

            $owners = $organization->ownerMember()->lockForUpdate()->get();

            if ($owners->count() !== 1) {
                throw new RuntimeException('Organization ownership invariant violated: exactly one owner must exist.');
            }

            $currentOwner = $owners->first();

            if (! $currentOwner instanceof Model || ! $currentOwner->is($actor)) {
                throw new AuthorizationException('Only the current owner can transfer organization ownership.');
            }

            if ($actor->is($newOwner)) {
                return $organization;
            }

            $target = $organization->members()->lockForUpdate()->whereKey($newOwner->getKey())->first();

            if (! $target instanceof Model) {
                throw new RuntimeException('The new owner must already be an organization member.');
            }

            if (! $newOwner->exists || ! $target->is($newOwner) || ! is_a($newOwner, $target::class)) {
                throw new InvalidArgumentException('The new owner must use the organization member model.');
            }

            $targetRole = MemberRole::fromSpatieRoleName((string) data_get($target->getRelationValue('pivot'), 'role'));

            if ($currentOwner->is($target)) {
                return $organization;
            }

            $members = $organization->members();
            if ($members->updateExistingPivot($currentOwner->getKey(), ['role' => MemberRole::Admin->spatieRoleName()]) !== 1
                || $members->updateExistingPivot($target->getKey(), ['role' => MemberRole::Owner->spatieRoleName()]) !== 1) {
                throw new RuntimeException('Organization ownership transfer did not update both membership records.');
            }

            $this->roleSync->revokeFromUser($organization, $currentOwner, MemberRole::Owner);
            $this->roleSync->assignToUser($organization, $currentOwner, MemberRole::Admin);

            if ($targetRole !== null && $targetRole !== MemberRole::Owner) {
                $this->roleSync->revokeFromUser($organization, $target, $targetRole);
            }

            $this->roleSync->assignToUser($organization, $target, MemberRole::Owner);

            $organization->getConnection()->afterCommit(fn () => $this->lifecycleHook->ownershipTransferred($organization, $currentOwner, $target, $actor));

            return $organization;
        });
    }
}
