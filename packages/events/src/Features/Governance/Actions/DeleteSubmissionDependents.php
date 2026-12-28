<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Governance\Actions;

use AIArmada\Events\Features\Governance\Models\EventSubmission;
use AIArmada\Events\Features\Governance\Models\EventSubmissionAttachment;
use AIArmada\Events\Features\Governance\Models\EventSubmissionLog;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Database\Eloquent\Model;

final class DeleteSubmissionDependents
{
    public function handle(EventSubmission $submission): void
    {
        $submission->getConnection()->transaction(function () use ($submission): void {
            $submissionId = (string) $submission->getKey();

            $this->deleteThroughModels(EventSubmissionLog::class, $submissionId);
            $this->deleteThroughModels(EventSubmissionAttachment::class, $submissionId);
            $this->deleteApprovalRequests($submissionId, $submission->getMorphClass());
        });
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function deleteThroughModels(string $modelClass, string $submissionId): void
    {
        $modelClass::query()
            ->where('event_submission_id', $submissionId)
            ->chunkById(200, function (iterable $children): void {
                foreach ($children as $child) {
                    $child->delete();
                }
            });
    }

    private function deleteApprovalRequests(string $submissionId, string $submissionMorphClass): void
    {
        $approvalRequestClass = ModelResolver::approvalRequestClass();

        $approvalRequestClass::query()
            ->where('approvable_type', $submissionMorphClass)
            ->where('approvable_id', $submissionId)
            ->chunkById(200, function (iterable $children): void {
                foreach ($children as $child) {
                    $child->delete();
                }
            });
    }
}
