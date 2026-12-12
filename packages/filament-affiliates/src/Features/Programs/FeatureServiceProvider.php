<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Programs;

use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\FilamentAffiliates\Contracts\AdminPanelContribution;
use AIArmada\FilamentAffiliates\Contracts\AffiliateRelationContribution;
use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Policies\AffiliateProgramPolicy;
use AIArmada\FilamentAffiliates\Features\Programs\Extensions\AffiliateRelations;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(Extensions\AdminPanelContribution::class, AdminPanelContribution::class);
        $this->app->tag(AffiliateRelations::class, AffiliateRelationContribution::class);

        $app->bind(Api\ProgramAdminLinks::class, Queries\ProgramResourceLinks::class);
    }

    public function boot(): void
    {
        Gate::policy(AffiliateProgram::class, AffiliateProgramPolicy::class);
    }
}
