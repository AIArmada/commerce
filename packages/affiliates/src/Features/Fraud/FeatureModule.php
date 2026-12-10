<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Fraud;

use AIArmada\Affiliates\Features\Fraud\Actions\AnalyzeFraud;
use AIArmada\Affiliates\Features\Fraud\Actions\ReviewFraudSignal;
use AIArmada\Affiliates\Features\Fraud\Api\FraudApi;
use AIArmada\Affiliates\Features\Fraud\Api\FraudReviewApi;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalReader;
use AIArmada\Affiliates\Features\Fraud\Queries\FraudSignalQuery;
use AIArmada\Affiliates\Platform\ExtensionRegistry;
use AIArmada\Affiliates\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $defaultStore = config('cache.default');
        $stores = config('cache.stores', []);

        if (is_array($stores)
            && ! isset($stores['affiliate-fraud-clicks'])
            && is_string($defaultStore)
            && isset($stores[$defaultStore])
            && is_array($stores[$defaultStore])) {
            config(['cache.stores.affiliate-fraud-clicks' => $stores[$defaultStore]]);
        }

        $app->singleton(FraudApi::class, AnalyzeFraud::class);
        $app->bind(FraudReviewApi::class, ReviewFraudSignal::class);
        $app->bind(FraudSignalReader::class, FraudSignalQuery::class);
        $app->bind(Api\FraudSignalMaintenance::class, Actions\MaintainFraudSignals::class);
        $app->tag($app->make(ExtensionRegistry::class)->classesFor('affiliates.fraud_rule'), 'affiliates.fraud_rule');
    }

    public function boot(Application $app): void
    {
        Relation::morphMap([
            'affiliate_fraud_signal' => Models\AffiliateFraudSignal::class,
        ], true);
    }
}
