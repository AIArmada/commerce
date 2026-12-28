<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Governance\Actions;

use AIArmada\Events\Features\Governance\Models\EventManagementAssignmentRequest;
use AIArmada\Events\Features\Governance\Models\EventModerationAction;
use AIArmada\Events\Features\Governance\Models\EventReport;
use AIArmada\Events\Features\Governance\Models\EventVerification;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class DeleteGovernanceScopeDependents
{
    public function deleteForScope(string $scopeType, string $scopeId, ?string $morphClass = null): void
    {
        if ($scopeType === 'registration') {
            $this->deleteRegistrationDependents($scopeId, $morphClass);

            return;
        }

        $column = match ($scopeType) {
            'event' => 'event_id',
            'occurrence' => 'event_occurrence_id',
            'session' => 'event_session_id',
            default => throw new InvalidArgumentException(sprintf('Unknown event scope type [%s].', $scopeType)),
        };

        $this->governanceConnection()->transaction(function () use ($scopeType, $scopeId, $column, $morphClass): void {
            if ($scopeType === 'event') {
                $this->deleteThroughModels(ModelResolver::escalationClass(), 'event_id', $scopeId);
            }

            $this->deleteThroughModels(ModelResolver::submissionClass(), $column, $scopeId);
            $this->deleteThroughModels(ModelResolver::managementAssignmentClass(), $column, $scopeId);
            $this->deleteThroughModels(EventVerification::class, $column, $scopeId);
            $this->deleteThroughModels(EventReport::class, $column, $scopeId);
            $this->deleteThroughModels(EventModerationAction::class, $column, $scopeId);

            $this->deleteMorphChildren(ModelResolver::approvalRequestClass(), 'approvable', $morphClass, $scopeId);
            $this->deleteMorphChildren(ModelResolver::managementAssignmentClass(), 'manageable', $morphClass, $scopeId);
            $this->deleteMorphChildren(EventManagementAssignmentRequest::class, 'manageable', $morphClass, $scopeId);
            $this->deleteMorphChildren(EventVerification::class, 'verifiable', $morphClass, $scopeId);
            $this->deleteMorphChildren(EventReport::class, 'reportable', $morphClass, $scopeId);
            $this->deleteMorphChildren(EventModerationAction::class, 'actionable', $morphClass, $scopeId);
        });
    }

    private function deleteRegistrationDependents(string $scopeId, ?string $morphClass): void
    {
        if ($morphClass === null) {
            return;
        }

        $this->governanceConnection()->transaction(function () use ($scopeId, $morphClass): void {
            $this->deleteMorphChildren(ModelResolver::approvalRequestClass(), 'approvable', $morphClass, $scopeId);
            $this->deleteMorphChildren(ModelResolver::approvalRequestClass(), 'target', $morphClass, $scopeId);
            $this->deleteMorphChildren(ModelResolver::submissionClass(), 'target', $morphClass, $scopeId);
            $this->deleteMorphChildren(ModelResolver::managementAssignmentClass(), 'manageable', $morphClass, $scopeId);
            $this->deleteMorphChildren(EventManagementAssignmentRequest::class, 'manageable', $morphClass, $scopeId);
            $this->deleteMorphChildren(EventVerification::class, 'verifiable', $morphClass, $scopeId);
            $this->deleteMorphChildren(EventReport::class, 'reportable', $morphClass, $scopeId);
            $this->deleteMorphChildren(EventModerationAction::class, 'actionable', $morphClass, $scopeId);
        });
    }

    private function governanceConnection(): Connection
    {
        $submissionClass = ModelResolver::submissionClass();

        return (new $submissionClass)->getConnection();
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function deleteThroughModels(string $modelClass, string $column, string $scopeId): void
    {
        $modelClass::query()
            ->where($column, $scopeId)
            ->chunkById(200, function (iterable $children): void {
                foreach ($children as $child) {
                    $child->delete();
                }
            });
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function deleteMorphChildren(string $modelClass, string $prefix, ?string $morphClass, string $scopeId): void
    {
        if ($morphClass === null) {
            return;
        }

        $modelClass::query()
            ->where($prefix . '_type', $morphClass)
            ->where($prefix . '_id', $scopeId)
            ->chunkById(200, function (iterable $children): void {
                foreach ($children as $child) {
                    $child->delete();
                }
            });
    }
}
