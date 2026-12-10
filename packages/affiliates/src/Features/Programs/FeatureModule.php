<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs;

use AIArmada\Affiliates\Contracts\CreativeCleanupQueue;
use AIArmada\Affiliates\Features\Programs\EntryPoints\Console\RetryCreativeAssetCleanupCommand;
use AIArmada\Affiliates\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->scoped(Api\MerchantCatalog::class, Queries\ProgramCatalogQuery::class);
        $app->bind(Api\ProgramAdministration::class, Actions\AdministerProgram::class);
        $app->bind(Api\ProgramReferenceReader::class, Queries\ProgramReferenceQuery::class);
        $app->bind(Api\TrackingProgramGuard::class, Queries\LockTrackingProgram::class);
        $app->bind(Api\ProgramTierAdministration::class, Actions\AdministerProgramTier::class);
        $app->bind(Api\MembershipAdministration::class, Actions\AdministerProgramMembership::class);
        $app->bind(Api\MembershipReviewApi::class, Actions\ReviewProgramMembership::class);
        $app->bind(Api\ProgramEnrollment::class, Actions\ManageProgramEnrollment::class);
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
    }

    public function boot(Application $app): void
    {
        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands([
                RetryCreativeAssetCleanupCommand::class,
            ]);
        });

        Relation::morphMap([
            'affiliate_program' => Models\AffiliateProgram::class,
            'affiliate_program_creative' => Models\AffiliateProgramCreative::class,
            'affiliate_program_membership' => Models\AffiliateProgramMembership::class,
            'affiliate_program_tier' => Models\AffiliateProgramTier::class,
        ], true);
    }
}
