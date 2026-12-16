<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs;

use AIArmada\Affiliates\Contracts\CreativeCleanupQueue;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->scoped(Api\MerchantCatalog::class, Queries\ProgramCatalogQuery::class);
        $app->bind(Api\ProgramAdministration::class, Actions\AdministerProgram::class);
        $app->bind(Api\ProgramReferenceReader::class, Queries\ProgramReferenceQuery::class);
        $app->bind(Api\TrackingProgramGuard::class, Queries\LockTrackingProgram::class);
        $app->bind(Api\ProgramTierAdministration::class, Actions\AdministerProgramTier::class);
        $app->bind(Api\MembershipAdministration::class, Actions\AdministerProgramMembership::class);
        $app->bind(Api\MembershipReviewApi::class, Actions\ReviewProgramMembership::class);
        $app->bind(Api\ProgramEnrollment::class, Actions\ManageProgramEnrollment::class);
        $app->bind(Api\ProgramParticipationAdministration::class, Actions\AdministerProgramParticipation::class);
        $app->bind(Api\ProgramParticipationReader::class, Queries\ProgramParticipationQuery::class);
        $app->scoped(Support\ProgramParticipationContext::class);
        $app->bind(Api\ProgramMembershipReader::class, Queries\ProgramMembershipQuery::class);
        $app->bind(Api\ProgramJoinReader::class, Queries\ProgramJoinQuery::class);
        $app->bind(Api\ProgramTierManagement::class, Actions\UpgradeProgramTier::class);
        $app->bind(Api\TierQualificationReader::class, Queries\ProgramTierQualificationQuery::class);
        $app->bind(Api\ProgramPortalReader::class, Queries\ProgramPortalQuery::class);
        $app->bind(Api\ProgramEligibilityReader::class, Queries\ProgramEligibilityQuery::class);
        $app->bind(Api\PortalCreativeReader::class, Queries\PortalCreativeQuery::class);
        $app->bind(Api\CreativeAdministration::class, Actions\AdministerCreative::class);
        $app->bind(CreativeCleanupQueue::class, Actions\ProcessCreativeAssetCleanup::class);
        $app->bind(Api\MembershipRemovalGuard::class, Queries\AssertNoProgramMembership::class);
        $app->bind(Api\ProgramPolicyReader::class, Queries\ProgramPolicyQuery::class);
        $app->bind(Api\ProgramPolicyAdministration::class, Actions\AdministerProgramPolicy::class);
    }

    public function boot(): void
    {
        Relation::morphMap([
            'affiliate_program' => Models\AffiliateProgram::class,
            'affiliate_program_creative' => Models\AffiliateProgramCreative::class,
            'affiliate_program_membership' => Models\AffiliateProgramMembership::class,
            'affiliate_program_tier' => Models\AffiliateProgramTier::class,
        ]);

        if ($this->app->runningInConsole()) {
            $this->commands([
                EntryPoints\Console\RetryCreativeAssetCleanupCommand::class,
            ]);
        }
    }
}
