<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Conversions\Api\LinkConversionReader;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class AffiliateLinkPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateLink::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliateLink $link): bool
    {
        return $this->hasModelPermission($user, AffiliateLink::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateLink::class, 'create');
    }

    public function update(Authorizable $user, AffiliateLink $link): bool
    {
        return $this->hasModelPermission($user, AffiliateLink::class, 'update');
    }

    public function delete(Authorizable $user, AffiliateLink $link): bool
    {
        return $this->hasModelPermission($user, AffiliateLink::class, 'delete')
            && ! app(LinkConversionReader::class)->hasLinkHistory((string) $link->getKey(), spl_object_id($link->getConnection()));
    }
}
