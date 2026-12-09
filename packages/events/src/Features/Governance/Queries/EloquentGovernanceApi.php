<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Governance\Queries;

use AIArmada\Events\Features\Governance\Actions\ResolveEventEscalationsAction;
use AIArmada\Events\Features\Governance\Api\GovernanceApi;
use AIArmada\Events\Platform\ModelResolver;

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
}
