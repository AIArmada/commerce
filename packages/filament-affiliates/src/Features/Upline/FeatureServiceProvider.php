<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Upline;

use AIArmada\Affiliates\Features\Upline\Models\AffiliateRank;
use AIArmada\Affiliates\Features\Upline\Models\AffiliateRankHistory;
use AIArmada\Affiliates\Features\Upline\Models\AffiliateUpline;
use AIArmada\FilamentAffiliates\Contracts\AdminPanelContribution;
use AIArmada\FilamentAffiliates\Contracts\AffiliateRelationContribution;
use AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Policies\AffiliateRankHistoryPolicy;
use AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Policies\AffiliateRankPolicy;
use AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Policies\AffiliateUplinePolicy;
use AIArmada\FilamentAffiliates\Features\Upline\Extensions\AffiliateRelations;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(Extensions\AdminPanelContribution::class, AdminPanelContribution::class);
        $this->app->tag(AffiliateRelations::class, AffiliateRelationContribution::class);
    }

    public function boot(): void
    {
        Gate::policy(AffiliateRank::class, AffiliateRankPolicy::class);
        Gate::policy(AffiliateRankHistory::class, AffiliateRankHistoryPolicy::class);
        Gate::policy(AffiliateUpline::class, AffiliateUplinePolicy::class);
    }
}
