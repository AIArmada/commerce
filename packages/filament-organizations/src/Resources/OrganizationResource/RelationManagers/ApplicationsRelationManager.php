<?php

declare(strict_types=1);

namespace AIArmada\FilamentOrganizations\Resources\OrganizationResource\RelationManagers;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers\ApplicationsRelationManager as MembershipApplicationsRelationManager;
use AIArmada\FilamentOrganizations\Resources\OrganizationResource;
use AIArmada\Organizations\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

final class ApplicationsRelationManager extends MembershipApplicationsRelationManager
{
    protected static function authorizeSubject(Model $subject): void
    {
        if (! $subject instanceof Organization) {
            throw new AuthorizationException;
        }

        OrganizationResource::authorizeRecord($subject, PermissionKey::forModel(Organization::class, 'manageMembers'));
    }
}
