<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Ledger;

use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;
use AIArmada\FilamentAffiliateNetwork\Features\Ledger\Api\StatementLinks;
use AIArmada\FilamentAffiliateNetwork\Features\Ledger\EntryPoints\Filament\Policies\MerchantStatementPolicy;
use AIArmada\FilamentAffiliateNetwork\Features\Ledger\Queries\StatementResourceLinks;
use AIArmada\FilamentAffiliateNetwork\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(StatementLinks::class, StatementResourceLinks::class);
    }

    public function boot(Application $app): void
    {
        Gate::policy($app->make(LedgerApi::class)->merchantStatementModelClass(), MerchantStatementPolicy::class);
    }
}
