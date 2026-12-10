<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations;

use AIArmada\Events\Contracts\EventRefundEligibility;
use AIArmada\Events\Contracts\EventRegistrationEligibility;
use AIArmada\Events\Contracts\EventRegistrationQuestionResolver;
use AIArmada\Events\Contracts\EventRegistrationScopeResolver;
use AIArmada\Events\Contracts\EventScopeCascadeDeleter;
use AIArmada\Events\Contracts\EventScopeCloner;
use AIArmada\Events\Contracts\RegistrationServiceInterface;
use AIArmada\Events\Events\EventRegistrationCancelled;
use AIArmada\Events\Features\Registrations\Actions\DefaultRegistrationService;
use AIArmada\Events\Features\Registrations\Api\ParticipantAttendancePass;
use AIArmada\Events\Features\Registrations\Api\RegistrationDeletionPreflight;
use AIArmada\Events\Features\Registrations\Api\RegistrationsApi;
use AIArmada\Events\Features\Registrations\EntryPoints\Listeners\CancelBundleChildrenOnParentCanceled;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationParticipant;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationQuestion;
use AIArmada\Events\Features\Registrations\Policies\EventRegistrationPolicy;
use AIArmada\Events\Features\Registrations\Queries\DefaultEventRefundEligibility;
use AIArmada\Events\Features\Registrations\Queries\DefaultEventRegistrationEligibility;
use AIArmada\Events\Features\Registrations\Queries\DefaultEventRegistrationQuestionResolver;
use AIArmada\Events\Features\Registrations\Queries\DefaultEventRegistrationScopeResolver;
use AIArmada\Events\Features\Registrations\Queries\EloquentParticipantAttendancePass;
use AIArmada\Events\Features\Registrations\Queries\EloquentRegistrationDeletionPreflight;
use AIArmada\Events\Features\Registrations\Queries\EloquentRegistrationsApi;
use AIArmada\Events\Features\Registrations\Support\RegistrationDeletionBatch;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->when(Actions\DeleteRegistrationDependents::class)->needs('$deleters')->give(static fn (): iterable => $app->tagged(EventScopeCascadeDeleter::class));

        $app->tag(Extensions\RegistrationsDeleteCascadeExtension::class, EventScopeCascadeDeleter::class);
        $app->tag(Extensions\RegistrationsCloneScopeExtension::class, EventScopeCloner::class);

        $this->defaultModelConfig('registration', EventRegistration::class);
        $app->instance('events.model-type.registration', EventRegistration::class);
        $this->defaultModelConfig('registration_question', EventRegistrationQuestion::class);
        $this->defaultModelConfig('registration_participant', EventRegistrationParticipant::class);

        $app->bind(RegistrationServiceInterface::class, DefaultRegistrationService::class);
        $app->bind(EventRegistrationEligibility::class, DefaultEventRegistrationEligibility::class);
        $app->bind(EventRegistrationScopeResolver::class, DefaultEventRegistrationScopeResolver::class);
        $app->bind(EventRegistrationQuestionResolver::class, DefaultEventRegistrationQuestionResolver::class);
        $app->bind(EventRefundEligibility::class, DefaultEventRefundEligibility::class);

        $app->scoped(RegistrationDeletionBatch::class);
        $app->bind(ParticipantAttendancePass::class, EloquentParticipantAttendancePass::class);
        $app->bind(RegistrationDeletionPreflight::class, EloquentRegistrationDeletionPreflight::class);
        $app->bind(RegistrationsApi::class, EloquentRegistrationsApi::class);
    }

    public function boot(): void
    {
        $app = $this->app;

        Gate::policy(ModelResolver::registrationClass(), EventRegistrationPolicy::class);

        $app->make(Dispatcher::class)
            ->listen(EventRegistrationCancelled::class, CancelBundleChildrenOnParentCanceled::class);
    }

    /**
     * @param  class-string  $model
     */
    private function defaultModelConfig(string $key, string $model): void
    {
        if (config('events.models.' . $key) !== null) {
            return;
        }

        config(['events.models.' . $key => $model]);
    }
}
