<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Governance\Queries;

use AIArmada\Events\Features\Governance\Actions\ResolveEventEscalationsAction;
use AIArmada\Events\Features\Governance\Api\GovernanceApi;
use AIArmada\Events\Features\Governance\Models\EventApprovalRequest;
use AIArmada\Events\Features\Governance\Models\EventSubmission;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

final class EloquentGovernanceApi implements GovernanceApi
{
    public function __construct(
        private readonly ResolveEventEscalationsAction $resolveEventEscalations,
    ) {}

    public function resolveEscalations(string $eventId): void
    {
        $this->resolveEventEscalations->handle($eventId);
    }

    public function submissionModelClass(): string
    {
        return ModelResolver::submissionClass();
    }

    public function approvalRequestModelClass(): string
    {
        return ModelResolver::approvalRequestClass();
    }

    public function submissionMorphClass(): string
    {
        $submissionClass = ModelResolver::submissionClass();

        return (new $submissionClass)->getMorphClass();
    }

    public function canModerateApproval(mixed $actor, string $approvalRequestId): bool
    {
        if (! $actor instanceof Authenticatable) {
            return false;
        }

        $approvalClass = ModelResolver::approvalRequestClass();
        $approval = $approvalClass::query()->whereKey($approvalRequestId)->first();

        if (! $approval instanceof EventApprovalRequest) {
            return false;
        }

        $submission = $approval->approvable;

        if (! $submission instanceof EventSubmission || $submission->event_id === null) {
            return false;
        }

        return Gate::forUser($actor)->allows('update', $submission);
    }
}
