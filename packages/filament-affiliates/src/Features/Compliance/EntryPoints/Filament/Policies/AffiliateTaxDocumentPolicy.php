<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Compliance\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Tax\Models\AffiliateTaxDocument;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class AffiliateTaxDocumentPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateTaxDocument::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliateTaxDocument $document): bool
    {
        return $this->hasModelPermission($user, AffiliateTaxDocument::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, AffiliateTaxDocument $document): bool
    {
        return $this->hasModelPermission($user, AffiliateTaxDocument::class, 'update');
    }

    public function delete(Authorizable $user, AffiliateTaxDocument $document): bool
    {
        return false;
    }
}
