<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions;

use AIArmada\Affiliates\Contracts\MerchantLedger;
use AIArmada\Affiliates\Features\Conversions\EntryPoints\Listeners\RunOrderCommissionPipeline;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Events\OrderRefundRecorded;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(Api\BalanceReader::class, Queries\ReadBalances::class);
        $app->bind(Api\ConversionHistoryReader::class, Queries\ReadConversionHistory::class);
        $app->bind(Api\ConversionInspectionReader::class, Queries\InspectConversion::class);
        $app->bind(Api\ConversionReportingReader::class, Queries\ReadConversionReporting::class);
        $app->bind(Api\ConversionStatisticsReader::class, Queries\ReadConversionStatistics::class);
        $app->bind(Api\LinkConversionReader::class, Queries\ReadLinkConversions::class);
        $app->bind(Api\ConversionAdministration::class, Actions\AdministerConversion::class);
        $app->bind(Api\ConversionSignalReader::class, Queries\ConversionSignalQuery::class);
        $app->bind(Api\UnusedAffiliateBalanceRemoval::class, Actions\RemoveUnusedAffiliateBalances::class);
        $app->bind(Api\ConversionAttributionMaintenance::class, Actions\DetachConversionAttribution::class);
        $app->bind(Api\CartConversionRecording::class, Actions\RecordAffiliateConversion::class);
        $app->bind(Api\OrderCommissionPipeline::class, EntryPoints\Listeners\RecordCommissionForOrder::class);
        $app->bind(Api\OrderLineRefundReversal::class, Actions\ReverseOrderLineCommission::class);
        $app->bind(Api\AwardPosting::class, Actions\RecordAffiliateAward::class);
        $app->bind(Api\OutcomePosting::class, Actions\RecordAffiliateOutcome::class);
        $app->bind(Api\PerformanceBonusPosting::class, Actions\AwardPerformanceBonuses::class);
        $app->bind(Api\PerformanceBonusQueries::class, Queries\QueryPerformanceBonuses::class);
        $app->bind(Api\ConversionMaturity::class, Actions\ProcessConversionMaturity::class);
        $app->bind(Api\ConversionQualification::class, Actions\RecordConversionQualification::class);
        $app->bind(Api\BudgetCommitmentGuard::class, Actions\CommitConversionBudget::class);
        $app->bind(Api\ConversionClassificationReader::class, Actions\NullConversionClassificationReader::class);
        $app->bind(Api\PriorAffiliateConversionReader::class, Actions\NullPriorAffiliateConversionReader::class);
        $app->bind(Api\ConversionPricingContextReader::class, Actions\BuildConversionPricingContext::class);
        $app->bind(Api\OrderLineBasisCalculation::class, Actions\CalculateOrderLineBasis::class);
        $app->bind(Api\ConversionDecisionReader::class, Queries\ReadConversionDecision::class);
        $app->bind(Api\AuthoritativeConversionSource::class, Actions\NullAuthoritativeConversionSource::class);
        $app->bind(Api\ConversionReconciliation::class, Actions\ReconcileAffiliateConversions::class);
        $app->bind(Api\PayoutConversionIntegrity::class, Queries\ReadPayoutConversionIntegrity::class);
        $app->bind(Api\PayoutConversionSelection::class, Queries\SelectPayoutConversions::class);
        $app->bind(Api\PayoutReservation::class, Actions\ReservePayoutFunds::class);
        $app->bind(Api\PayoutConversionSettlement::class, Actions\SettlePayoutConversions::class);
        $app->scoped(MerchantLedger::class, Actions\ExternalConversionLedger::class);
        $app->bind(Api\VerifiedServicePosting::class, Actions\ExternalConversionLedger::class);
    }

    public function boot(): void
    {
        if (
            config('affiliates.features.commission_tracking.enabled', true)
            && \class_exists(CommissionAttributionRequired::class)
            && \interface_exists(CartManagerInterface::class)
        ) {
            Event::listen(CommissionAttributionRequired::class, RunOrderCommissionPipeline::class);
        }

        if (
            config('affiliates.features.commission_tracking.enabled', true)
            && \class_exists(OrderRefundRecorded::class)
        ) {
            Event::listen(OrderRefundRecorded::class, EntryPoints\Listeners\ReverseLinesForOrderRefund::class);
        }

        Relation::morphMap([
            'affiliate_balance' => Models\AffiliateBalance::class,
            'affiliate_conversion' => Models\AffiliateConversion::class,
        ]);

        if ($this->app->runningInConsole()) {
            $this->commands([
                EntryPoints\Console\ProcessCommissionMaturityCommand::class,
                EntryPoints\Console\ReconcileAffiliateConversionsCommand::class,
            ]);
        }
    }
}
