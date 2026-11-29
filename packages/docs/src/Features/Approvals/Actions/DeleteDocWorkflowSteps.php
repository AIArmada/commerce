<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Approvals\Actions;

use AIArmada\Docs\Features\Approvals\Models\DocWorkflowStep;

final readonly class DeleteDocWorkflowSteps
{
    public function execute(string $workflowId): void
    {
        DocWorkflowStep::query()
            ->withoutOwnerScope()
            ->where('workflow_id', $workflowId)
            ->delete();
    }
}
