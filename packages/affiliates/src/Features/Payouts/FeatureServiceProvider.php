<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Payouts;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(Api\AnnualPayoutReader::class, Queries\ReadAnnualPayouts::class);
        $app->bind(Api\PayoutAccountingReader::class, Queries\ReadPayoutAccounting::class);
        $app->bind(Api\PayoutReservationReader::class, Queries\ReadPayoutReservation::class);
        $app->bind(Api\PayoutEventHistory::class, Queries\ReadPayoutEventHistory::class);
        $app->bind(Api\PayoutAdministration::class, Actions\AdministerPayout::class);
        $app->bind(Api\PayoutRemoval::class, Actions\DeleteUnusedPayout::class);
        $app->bind(Api\PayoutReconciliation::class, Actions\ReconcilePayout::class);
        $app->bind(Api\PayoutReconciliationQueries::class, Queries\PayoutReconciliationQuery::class);
        $app->bind(Api\PayoutReversal::class, Actions\ReverseStripePayout::class);
        $app->bind(Api\PayoutRelease::class, Actions\ReleasePayoutFunds::class);
        $app->bind(Api\ScheduledPayoutSweep::class, Actions\RunScheduledPayoutSweep::class);
        $app->bind(Api\PayoutHoldReader::class, Queries\ReadPayoutHolds::class);
        $app->bind(Api\PayoutHoldAdministration::class, Actions\AdministerPayoutHold::class);
        $app->bind(Api\PayoutMethodReader::class, Queries\ReadPayoutMethods::class);
        $app->bind(Api\PayoutMethodAdministration::class, Actions\AdministerPayoutMethod::class);
        $app->bind(Api\PayoutAllocationEvidence::class, Queries\ReadPayoutAllocationEvidence::class);
    }

    public function boot(): void
    {
        Relation::morphMap([
            'affiliate_payout' => Models\AffiliatePayout::class,
            'affiliate_payout_event' => Models\AffiliatePayoutEvent::class,
            'affiliate_payout_hold' => Models\AffiliatePayoutHold::class,
            'affiliate_payout_method' => Models\AffiliatePayoutMethod::class,
        ]);

        if ($this->app->runningInConsole()) {
            $this->commands([
                EntryPoints\Console\ExportAffiliatePayoutCommand::class,
                EntryPoints\Console\ProcessScheduledPayoutsCommand::class,
            ]);
        }
    }
}
