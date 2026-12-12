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
use AIArmada\Communications\Features\Aggregate\Api\CommunicationCancellation;
use AIArmada\Communications\Features\Aggregate\Api\CommunicationDependentsCleaner;
use AIArmada\Communications\Features\Aggregate\Api\DeliveryReferenceValidator;
use AIArmada\Communications\Features\Aggregate\Api\ManagedCommunicationRedrive;
use AIArmada\Communications\Features\Aggregate\Api\ScheduledCommunicationLifecycle;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationBatch;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationThread;
use AIArmada\Communications\Features\Aggregate\Policies\CommunicationBatchPolicy;
use AIArmada\Communications\Features\Aggregate\Policies\CommunicationThreadPolicy;
use AIArmada\Communications\Features\Aggregate\Queries\AggregateRelationModelsResolver;
use AIArmada\Communications\Features\Aggregate\Queries\ValidateDeliveryReferences;
use AIArmada\Communications\Runtime\AggregateRelationModels;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CommunicationReferenceWriter::class, AttachCommunicationReferenceAction::class);
        $this->app->bind(CommunicationCreator::class, CreateCommunicationAction::class);
        $this->app->bind(NotificationContentCapture::class, CaptureRecipientContent::class);
        $this->app->bind(CommunicationStatusRecalculator::class, RecalculateCommunicationStatusAction::class);
        $this->app->bind(AggregateRelationModels::class, AggregateRelationModelsResolver::class);
        $this->app->bind(DeliveryReferenceValidator::class, ValidateDeliveryReferences::class);
        $this->app->bind(CommunicationCancellation::class, CancelCommunicationAction::class);
        $this->app->bind(CommunicationDependentsCleaner::class, CleanupCommunicationDependents::class);
        $this->app->bind(InboxCommunicationCreator::class, CreateInboxCommunication::class);
        $this->app->bind(ManagedCommunicationRedrive::class, ManageScheduledCommunications::class);
        $this->app->bind(ScheduledCommunicationLifecycle::class, ManageScheduledCommunications::class);
    }

    public function boot(): void
    {
        Gate::policy(CommunicationBatch::class, CommunicationBatchPolicy::class);
        Gate::policy(CommunicationThread::class, CommunicationThreadPolicy::class);
    }
}
