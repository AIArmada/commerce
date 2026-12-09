<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Governance\Api;

interface GovernanceApi
{
    public function resolveEscalations(string $eventId): void;

    public function submissionModelClass(): string;

    public function approvalRequestModelClass(): string;

    public function submissionMorphClass(): string;

    public function canModerateApproval(mixed $actor, string $approvalRequestId): bool;
}
