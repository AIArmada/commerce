<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Aggregate;

use AIArmada\Communications\Contracts\CommunicationCreator;
use AIArmada\Communications\Contracts\CommunicationReferenceWriter;
use AIArmada\Communications\Contracts\CommunicationStatusRecalculator;
use AIArmada\Communications\Contracts\InboxCommunicationCreator;
use AIArmada\Communications\Contracts\NotificationContentCapture;
use AIArmada\Communications\Features\Aggregate\Actions\AttachCommunicationReferenceAction;
use AIArmada\Communications\Features\Aggregate\Actions\CancelCommunicationAction;
use AIArmada\Communications\Features\Aggregate\Actions\CaptureRecipientContent;
use AIArmada\Communications\Features\Aggregate\Actions\CleanupCommunicationDependents;
use AIArmada\Communications\Features\Aggregate\Actions\CreateCommunicationAction;
use AIArmada\Communications\Features\Aggregate\Actions\CreateInboxCommunication;
use AIArmada\Communications\Features\Aggregate\Actions\ManageScheduledCommunications;
use AIArmada\Communications\Features\Aggregate\Actions\RecalculateCommunicationStatusAction;
use AIArmada\Communications\Features\Aggregate\Actions\RestoreCancelledCommunicationStatus;
use AIArmada\Communications\Features\Aggregate\Api\AggregateApi;
use AIArmada\Communications\Features\Aggregate\Api\CancelledCommunicationStatusRestorer;
use AIArmada\Communications\Features\Aggregate\Api\CommunicationCancellation;
use AIArmada\Communications\Features\Aggregate\Api\CommunicationDependentsCleaner;
use AIArmada\Communications\Features\Aggregate\Api\DeliveryReferenceValidator;
use AIArmada\Communications\Features\Aggregate\Api\ManagedCommunicationRedrive;
use AIArmada\Communications\Features\Aggregate\Api\ScheduledCommunicationLifecycle;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationBatch;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationThread;
use AIArmada\Communications\Features\Aggregate\Policies\CommunicationBatchPolicy;
use AIArmada\Communications\Features\Aggregate\Policies\CommunicationThreadPolicy;
use AIArmada\Communications\Features\Aggregate\Queries\EloquentAggregateApi;
use AIArmada\Communications\Features\Aggregate\Queries\ValidateDeliveryReferences;
use AIArmada\Communications\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(DeliveryReferenceValidator::class, ValidateDeliveryReferences::class);
        $app->bind(CommunicationCancellation::class, CancelCommunicationAction::class);
        $app->bind(CommunicationDependentsCleaner::class, CleanupCommunicationDependents::class);
        $app->bind(InboxCommunicationCreator::class, CreateInboxCommunication::class);
        $app->bind(ManagedCommunicationRedrive::class, ManageScheduledCommunications::class);
        $app->bind(ScheduledCommunicationLifecycle::class, ManageScheduledCommunications::class);
        $app->bind(AggregateApi::class, EloquentAggregateApi::class);
        $app->bind(CommunicationReferenceWriter::class, AttachCommunicationReferenceAction::class);
        $app->bind(CommunicationCreator::class, CreateCommunicationAction::class);
        $app->bind(NotificationContentCapture::class, CaptureRecipientContent::class);
        $app->bind(CommunicationStatusRecalculator::class, RecalculateCommunicationStatusAction::class);
        $app->bind(CancelledCommunicationStatusRestorer::class, RestoreCancelledCommunicationStatus::class);
    }

    public function boot(Application $app): void
    {
        Gate::policy(CommunicationBatch::class, CommunicationBatchPolicy::class);
        Gate::policy(CommunicationThread::class, CommunicationThreadPolicy::class);
    }
}
