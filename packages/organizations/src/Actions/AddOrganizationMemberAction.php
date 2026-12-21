<?php

declare(strict_types=1);

namespace AIArmada\Organizations\Actions;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Support\LockedMembershipSubject;
use AIArmada\Organizations\Authorization\OrganizationAuthorization;
use AIArmada\Organizations\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class AddOrganizationMemberAction
{
    public function __construct(
        private OrganizationAuthorization $authorization,
        private AddMemberAction $action,
    ) {}

    public function handle(Organization $organization, Model $actor, Model | string $member, MemberRole $role): void
    {
        LockedMembershipSubject::run($organization, function (LockedMembershipSubject $locked) use ($actor, $member, $role): void {
            $organization = $locked->subject();
            assert($organization instanceof Organization);
            $this->authorization->authorize($actor, $organization, PermissionKey::forModel(Organization::class, 'manageMembers'));

            if ($role === MemberRole::Owner) {
                throw new AuthorizationException('Use the ownership transfer workflow to assign an owner.');
            }

            $query = $organization->members()->getRelated()->newQuery();
            $resolved = null;

            if (is_string($member)) {
                $email = mb_strtolower(mb_trim($member));
                $matches = $query->whereRaw('LOWER(email) = ?', [$email])->limit(2)->get();

                if ($matches->count() > 1) {
                    throw ValidationException::withMessages(['email' => 'Multiple members match this email address.']);
                }

                $resolved = $matches->first();
            } else {
                $resolved = $query->whereKey($member->getKey())->first();
            }

            if ($member instanceof Model && (! $member->exists || $resolved === null || ! $resolved->is($member) || ! is_a($member, $resolved::class))) {
                throw new InvalidArgumentException('The member must use the organization member model.');
            }

            if ($resolved === null) {
                throw ValidationException::withMessages(['email' => 'Unable to add this member.']);
            }

            $this->action->handle($locked, $resolved, $role);
        });
    }
}
