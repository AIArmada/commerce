<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Segmentation;

use AIArmada\Customers\Features\Segmentation\Actions\AssignCustomerToSegment;
use AIArmada\Customers\Features\Segmentation\Actions\CleanupCustomerMemberships;
use AIArmada\Customers\Features\Segmentation\Actions\DetachDeletedSegmentMemberships;
use AIArmada\Customers\Features\Segmentation\Actions\EvaluateCustomerSegments;
use AIArmada\Customers\Features\Segmentation\Actions\RebuildAllSegments;
use AIArmada\Customers\Features\Segmentation\Actions\RemoveCustomerFromSegment;
use AIArmada\Customers\Features\Segmentation\Actions\SyncManualSegmentMemberships;
use AIArmada\Customers\Features\Segmentation\Actions\TransferCustomerMemberships;
use AIArmada\Customers\Features\Segmentation\Actions\TransferSegmentMemberships;
use AIArmada\Customers\Features\Segmentation\Api\CustomerMembershipCleaner;
use AIArmada\Customers\Features\Segmentation\Api\CustomerMembershipTransfer;
use AIArmada\Customers\Features\Segmentation\Api\SegmentationApi;
use AIArmada\Customers\Features\Segmentation\EntryPoints\Commands\RebuildSegmentsCommand;
use AIArmada\Customers\Features\Segmentation\EntryPoints\Policies\CustomerGroupPolicy;
use AIArmada\Customers\Features\Segmentation\EntryPoints\Policies\SegmentPolicy;
use AIArmada\Customers\Features\Segmentation\Models\CustomerGroup;
use AIArmada\Customers\Features\Segmentation\Models\Segment;
use AIArmada\Customers\Features\Segmentation\Queries\EloquentSegmentationApi;
use AIArmada\Customers\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(CustomerMembershipCleaner::class, CleanupCustomerMemberships::class);
        $app->bind(CustomerMembershipTransfer::class, TransferCustomerMemberships::class);
        $app->bind(AssignCustomerToSegment::class);
        $app->bind(RemoveCustomerFromSegment::class);
        $app->bind(RebuildAllSegments::class);
        $app->bind(EvaluateCustomerSegments::class);
        $app->bind(SyncManualSegmentMemberships::class);
        $app->bind(TransferSegmentMemberships::class);
        $app->bind(DetachDeletedSegmentMemberships::class);
        $app->bind(SegmentationApi::class, EloquentSegmentationApi::class);
    }

    public function boot(Application $app): void
    {
        Gate::policy(Segment::class, SegmentPolicy::class);
        Gate::policy(CustomerGroup::class, CustomerGroupPolicy::class);

        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands([
                RebuildSegmentsCommand::class,
            ]);
        });
    }
}
