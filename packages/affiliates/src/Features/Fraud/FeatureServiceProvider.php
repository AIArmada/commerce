<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Fraud;

use AIArmada\Affiliates\Features\Fraud\Actions\AnalyzeFraud;
use AIArmada\Affiliates\Features\Fraud\Actions\ReviewFraudSignal;
use AIArmada\Affiliates\Features\Fraud\Api\FraudApi;
use AIArmada\Affiliates\Features\Fraud\Api\FraudReviewApi;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalReader;
use AIArmada\Affiliates\Features\Fraud\Queries\FraudSignalQuery;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->singleton(FraudApi::class, AnalyzeFraud::class);
        $app->bind(FraudReviewApi::class, ReviewFraudSignal::class);
        $app->bind(FraudSignalReader::class, FraudSignalQuery::class);
        $app->bind(Api\FraudSignalMaintenance::class, Actions\MaintainFraudSignals::class);
        $app->tag([
            Extensions\ClickVelocityRule::class,
            Extensions\GeoAnomalyRule::class,
            Extensions\FingerprintRepeatRule::class,
            Extensions\SelfReferralRule::class,
            Extensions\ConversionVelocityRule::class,
            Extensions\FastConversionRule::class,
        ], 'affiliates.fraud_rule');
    }

    public function boot(): void
    {
        Relation::morphMap([
            'affiliate_fraud_signal' => Models\AffiliateFraudSignal::class,
        ]);
    }
}
