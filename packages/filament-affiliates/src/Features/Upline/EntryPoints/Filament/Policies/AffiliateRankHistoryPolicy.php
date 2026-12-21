<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Upline\Models\AffiliateRankHistory;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class AffiliateRankHistoryPolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, AffiliateRankHistory::class, 'viewAny');
    }

    public function view(Authorizable $user, AffiliateRankHistory $history): bool
    {
        return $this->hasModelPermission($user, AffiliateRankHistory::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return false;
    }

    public function update(Authorizable $user, AffiliateRankHistory $history): bool
    {
        return false;
    }

    public function delete(Authorizable $user, AffiliateRankHistory $history): bool
    {
        return false;
    }
}
