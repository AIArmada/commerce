<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Identity\EntryPoints\Filament\Policies;

use AIArmada\Affiliates\Features\Conversions\Api\ConversionHistoryReader;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAccountingReader;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\CommerceSupport\Policies\AuthorizesModelPermissions;
use Illuminate\Contracts\Auth\Access\Authorizable;

final class AffiliatePolicy
{
    use AuthorizesModelPermissions;

    public function viewAny(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Affiliate::class, 'viewAny');
    }

    public function view(Authorizable $user, Affiliate $affiliate): bool
    {
        return $this->hasModelPermission($user, Affiliate::class, 'view');
    }

    public function create(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Affiliate::class, 'create');
    }

    public function update(Authorizable $user, Affiliate $affiliate): bool
    {
        return $this->hasModelPermission($user, Affiliate::class, 'update');
    }

    public function delete(Authorizable $user, Affiliate $affiliate): bool
    {
        return $this->hasModelPermission($user, Affiliate::class, 'delete')
            && ! app(ConversionHistoryReader::class)->hasAffiliateHistory((string) $affiliate->getKey(), spl_object_id($affiliate->getConnection()))
            && ! app(PayoutAccountingReader::class)->hasAffiliateHistory((string) $affiliate->getKey(), spl_object_id($affiliate->getConnection()));
    }

    public function approve(Authorizable $user, Affiliate $affiliate): bool
    {
        return $this->hasModelPermission($user, Affiliate::class, 'approve');
    }

    public function payout(Authorizable $user): bool
    {
        return $this->hasModelPermission($user, Affiliate::class, 'payout')
            || $this->hasModelPermission($user, AffiliatePayout::class, 'update');
    }
}
