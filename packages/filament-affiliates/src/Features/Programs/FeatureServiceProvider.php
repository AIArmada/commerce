<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Programs;

use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Policies\AffiliateProgramPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(\AIArmada\FilamentAffiliates\Features\Programs\Extensions\AdminPanelContribution::class, \AIArmada\FilamentAffiliates\Contracts\AdminPanelContribution::class);
        $this->app->tag(\AIArmada\FilamentAffiliates\Features\Programs\Extensions\AffiliateRelations::class, \AIArmada\FilamentAffiliates\Contracts\AffiliateRelationContribution::class);

        $app->bind(Api\ProgramAdminLinks::class, Queries\ProgramResourceLinks::class);
    }

    public function boot(): void
    {
        Gate::policy(AffiliateProgram::class, AffiliateProgramPolicy::class);
    }
}
