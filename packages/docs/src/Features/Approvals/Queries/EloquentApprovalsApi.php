<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Approvals\Queries;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Docs\Enums\DocApprovalStatus;
use AIArmada\Docs\Features\Approvals\Actions\DecideDocApproval;
use AIArmada\Docs\Features\Approvals\Actions\ManageDocApprovalRequests;
use AIArmada\Docs\Features\Approvals\Api\ApprovalsApi;
use AIArmada\Docs\Features\Approvals\Models\DocApproval;
use Illuminate\Database\Eloquent\Builder;

final readonly class EloquentApprovalsApi implements ApprovalsApi
{
    public function __construct(
        private DecideDocApproval $decisions,
        private ManageDocApprovalRequests $requests,
    ) {}

    public function approvalModelClass(): string
    {
        return DocApproval::class;
    }

    public function pendingCountForAssignee(string $userId): int
    {
        return OwnerUiScope::apply(DocApproval::query(), includeGlobal: false)
            ->where('assigned_to', $userId)
            ->where('status', DocApprovalStatus::Pending)
            ->whereHas('doc', static fn (Builder $query): Builder => OwnerUiScope::apply($query, includeGlobal: false))
            ->count();
    }

    public function decideApproval(string $docId, string $approvalId, string $actorId, bool $approve, ?string $comments = null, bool $canDecideUnassigned = false): void
    {
        $this->decisions->decide($docId, $approvalId, $actorId, $approve, $comments, $canDecideUnassigned);
    }

    public function requestApproval(string $docId, string $actorId, ?string $assigneeId = null, ?string $expiresAt = null, ?string $comments = null): string
    {
        return $this->requests->request($docId, $actorId, $assigneeId, $expiresAt, $comments);
    }

    public function removeApprovals(string $docId, array $approvalIds): void
    {
        $this->requests->remove($docId, $approvalIds);
    }
}
