<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Ledger;

use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\FilamentAffiliateNetwork\Features\Ledger\Api\StatementLinks;
use AIArmada\FilamentAffiliateNetwork\Features\Ledger\EntryPoints\Filament\Policies\MerchantStatementPolicy;
use AIArmada\FilamentAffiliateNetwork\Features\Ledger\Queries\StatementResourceLinks;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(\AIArmada\FilamentAffiliateNetwork\Features\Ledger\Extensions\PanelContribution::class, \AIArmada\FilamentAffiliateNetwork\Contracts\PanelContribution::class);

        $this->app->bind(StatementLinks::class, StatementResourceLinks::class);
    }

    public function boot(): void
    {
        Gate::policy(MerchantStatement::class, MerchantStatementPolicy::class);
    }
}
