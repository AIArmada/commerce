<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution;

use AIArmada\Affiliates\Contracts\AffiliateRemovalGuard;
use AIArmada\Links\Contracts\LinkGateInterface;
use AIArmada\Links\Events\LinkClicked;
use AIArmada\Links\LinksServiceProvider;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(Api\AttributionLookup::class, Queries\ReadAttributions::class);
        $app->bind(Api\TouchpointReader::class, Queries\ReadTouchpoints::class);
        $app->bind(Api\AttributionActivity::class, Actions\TouchAffiliateAttribution::class);
        $app->bind(Api\AttributionSignalReader::class, Queries\AttributionSignalQuery::class);
        $app->bind(Api\AttributionConversionReader::class, Queries\ReadAttributionConversions::class);
        $app->bind(Api\AttributionReportingReader::class, Queries\ReadAttributionReporting::class);
        $app->singleton(Api\AttributionDistribution::class, Queries\DistributeAttribution::class);
        $app->tag([
            Extensions\LastTouchAttribution::class,
            Extensions\FirstTouchAttribution::class,
            Extensions\LinearAttribution::class,
        ], 'affiliates.attribution_strategy');
        $app->bind(Api\AttributionRemoval::class, Actions\DeleteAttributions::class);
        $app->bind(Api\AttributionTracking::class, Actions\TrackAffiliateVisit::class);
        $app->bind(Api\CartAttribution::class, Actions\AttachAffiliateToCart::class);
        $app->bind(Api\TrackingLinkAdministration::class, Actions\ManageTrackingLinks::class);
        $app->bind(Api\PromotionCodeAdministration::class, Actions\ManagePromotionCodes::class);
        $app->bind(Api\MerchantEventIdentityClaims::class, Actions\ClaimMerchantEventIdentity::class);
        $app->bind(Api\MerchantEventCorrectionClaims::class, Actions\ClaimMerchantEventCorrection::class);
        $app->bind(Api\ConversionEvidenceClaims::class, Actions\ManageConversionEvidenceClaims::class);
        $app->bind(Api\ConversionEvidenceClaimNotifications::class, Actions\ManageConversionEvidenceClaimNotifications::class);
        $app->tag([Actions\ManagePromotionCodes::class], AffiliateRemovalGuard::class);
        $app->bind(Api\TrackingLinkReader::class, Queries\ReadTrackingLinks::class);
        $app->bind(Api\CustomerAssignmentReader::class, Queries\ReadCustomerAssignments::class);
        $app->bind(Api\CustomerAssignmentAdministration::class, Actions\ManageCustomerAssignments::class);
        $app->bind(Api\CustomerAssignmentRemovalGuard::class, Queries\AssertNoLiveCustomerAssignment::class);
    }

    public function boot(): void
    {
        Relation::morphMap([
            'affiliate_attribution' => Models\AffiliateAttribution::class,
            'affiliate_link' => Models\AffiliateLink::class,
            'affiliate_touchpoint' => Models\AffiliateTouchpoint::class,
        ]);

        $app = $this->app;

        if (\class_exists(LinksServiceProvider::class)) {
            $app->tag([Extensions\AffiliateLinkGate::class], LinkGateInterface::class);
            Event::listen(LinkClicked::class, EntryPoints\Listeners\SynchronizeAffiliateLinkClicks::class);
        }
    }
}
