<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Ledger\EntryPoints\Filament\Policies;

use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\FilamentAffiliateNetwork\Platform\NetworkAdminAccess;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;

final class MerchantStatementPolicy
{
    public function viewAny(Authorizable $user): bool
    {
        return NetworkAdminAccess::allows($user);
    }

    public function view(Authorizable $user, Model $statement): bool
    {
        return NetworkAdminAccess::allows($user);
    }

    public function create(Authorizable $user): bool
    {
        return NetworkAdminAccess::allows($user);
    }

    public function update(Authorizable $user, Model $statement): bool
    {
        return NetworkAdminAccess::allows($user);
    }

    public function delete(Authorizable $user, Model $statement): bool
    {
        $status = $statement->getAttribute('status');

        return NetworkAdminAccess::allows($user)
            && $status instanceof SettlementStatus
            && $status->value === 'draft';
    }

    public function deleteAny(Authorizable $user): bool
    {
        return NetworkAdminAccess::allows($user);
    }
}
