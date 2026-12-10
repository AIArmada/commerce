<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Payouts;

use AIArmada\Affiliates\Features\Payouts\EntryPoints\Console\ExportAffiliatePayoutCommand;
use AIArmada\Affiliates\Features\Payouts\EntryPoints\Console\ProcessScheduledPayoutsCommand;
use AIArmada\Affiliates\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(Api\PayoutSettingsAdministration::class, Actions\UpdateAffiliatePayoutSettings::class);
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
    }

    public function boot(Application $app): void
    {
        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands([
                ExportAffiliatePayoutCommand::class,
                ProcessScheduledPayoutsCommand::class,
            ]);
        });

        Relation::morphMap([
            'affiliate_payout' => Models\AffiliatePayout::class,
            'affiliate_payout_event' => Models\AffiliatePayoutEvent::class,
            'affiliate_payout_hold' => Models\AffiliatePayoutHold::class,
            'affiliate_payout_method' => Models\AffiliatePayoutMethod::class,
        ], true);
    }
}
