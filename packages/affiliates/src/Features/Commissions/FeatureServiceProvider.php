<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(Api\CommissionTemplateAdministration::class, Actions\AdministerCommissionTemplates::class);
        $app->bind(Api\CommissionTemplateReader::class, Queries\CommissionTemplateQuery::class);
        $app->bind(Api\VolumeTierAdministration::class, Actions\AdministerVolumeTier::class);
        $app->bind(Api\VolumeTierReader::class, Queries\VolumeTierQuery::class);
        $app->bind(Api\ProgramCommissionCleanup::class, Actions\DeleteProgramCommissionConfiguration::class);
        $app->bind(Api\CommissionPricing::class, Queries\CalculateCommissionPricing::class);
        $app->bind(Api\CommissionRuleCalculation::class, Actions\CalculateRuleCommission::class);
        $app->bind(Api\CommissionRulePreview::class, Queries\FindCommissionRules::class);
        $app->bind(Api\PerformanceBonusCalculation::class, Queries\CalculatePerformanceBonuses::class);
        $app->bind(Api\PromotionUsage::class, Actions\ConsumePromotionUsage::class);
        $app->bind(Api\ProgramCommissionAdministration::class, Actions\AdministerProgramCommissions::class);
        $app->bind(Api\CommissionCatalogReader::class, Queries\CommissionCatalogQuery::class);
        $app->bind(Api\CommissionRatePolicyReader::class, Queries\ReadCommissionRatePolicy::class);
    }

    public function boot(): void
    {
        Relation::morphMap([
            'affiliate_commission_promotion' => Models\AffiliateCommissionPromotion::class,
            'affiliate_commission_rule' => Models\AffiliateCommissionRule::class,
            'affiliate_commission_template' => Models\AffiliateCommissionTemplate::class,
            'affiliate_volume_tier' => Models\AffiliateVolumeTier::class,
        ]);

        if ($this->app->runningInConsole()) {
            $this->commands([
                EntryPoints\Console\AwardPerformanceBonusesCommand::class,
            ]);
        }
    }
}
