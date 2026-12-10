<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Approvals\Api;

interface ApprovalsApi
{
    /** @return class-string */
    public function approvalModelClass(): string;

    public function pendingCountForAssignee(string $userId): int;

    public function decideApproval(string $docId, string $approvalId, string $actorId, bool $approve, ?string $comments = null, bool $canDecideUnassigned = false): void;

    public function requestApproval(string $docId, string $actorId, ?string $assigneeId = null, ?string $expiresAt = null, ?string $comments = null): string;

    /** @param list<string> $approvalIds */
    public function removeApprovals(string $docId, array $approvalIds): void;
}
