<?php

declare(strict_types=1);

namespace AIArmada\FilamentOrganizations\Resources\OrganizationResource\RelationManagers;

use AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers\MembersRelationManager as MembershipMembersRelationManager;
use AIArmada\FilamentOrganizations\Resources\OrganizationResource;
use AIArmada\Organizations\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class MembersRelationManager extends MembershipMembersRelationManager
{
    protected static function authorizeSubject(Model $subject): void
    {
        if (! $subject instanceof Organization) {
            throw new AuthorizationException;
        }

        OrganizationResource::authorizeRecord($subject, 'organization.manage-members');
    }

    /** @return Builder<Model> */
    protected function eligibleUsers(Model $subject): Builder
    {
        return $this->memberRelationship($subject)->getModel()->newQuery();
    }

    /** @return BelongsToMany<Model, Model> */
    protected function memberRelationship(Model $subject): BelongsToMany
    {
        if (! $subject instanceof Organization) {
            throw new AuthorizationException;
        }

        return $subject->members();
    }
}
