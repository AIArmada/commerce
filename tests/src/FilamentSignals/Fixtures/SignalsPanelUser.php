<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\FilamentSignals\Fixtures;

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

final class SignalsPanelUser extends User implements FilamentUser, HasTenants
{
    public function canAccessPanel(Panel $panel): bool
    {
        return in_array($panel->getId(), ['signals-test', 'signals-tenant-test', 'signals-domain-tenant-test'], true);
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return (string) $tenant->getKey() === (string) $this->getKey();
    }

    /**
     * @return Collection<int, Model>
     */
    public function getTenants(Panel $panel): Collection
    {
        return new Collection([$this]);
    }
}
