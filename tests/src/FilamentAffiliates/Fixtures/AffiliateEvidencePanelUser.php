<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\FilamentAffiliates\Fixtures;

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;

final class AffiliateEvidencePanelUser extends User implements FilamentUser
{
    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'affiliate-evidence-test';
    }
}
