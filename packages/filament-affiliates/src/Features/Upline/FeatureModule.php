<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Upline;

use AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Policies\AffiliateRankHistoryPolicy;
use AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Policies\AffiliateRankPolicy;
use AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Policies\AffiliateUplinePolicy;
use AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Resources\AffiliateRankHistoryResource;
use AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Resources\AffiliateRankResource;
use AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Resources\AffiliateUplineResource;
use AIArmada\FilamentAffiliates\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        Gate::policy(AffiliateRankResource::getModel(), AffiliateRankPolicy::class);
        Gate::policy(AffiliateRankHistoryResource::getModel(), AffiliateRankHistoryPolicy::class);
        Gate::policy(AffiliateUplineResource::getModel(), AffiliateUplinePolicy::class);
    }
}
