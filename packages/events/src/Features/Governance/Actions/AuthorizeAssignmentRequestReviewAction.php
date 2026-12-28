<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Governance\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Events\Contracts\CanManageEventsFor;
use AIArmada\Events\Features\Governance\Models\EventManagementAssignment;
use AIArmada\Events\Features\Governance\Models\EventManagementAssignmentRequest;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

final class AuthorizeAssignmentRequestReviewAction
{
    public function handle(EventManagementAssignmentRequest $request, Model $reviewer): void
    {
        $requestorType = $request->getAttribute('requestor_type');
        $requestorId = $request->getAttribute('requestor_id');

        if ((string) $requestorType === $reviewer->getMorphClass()
            && (string) $requestorId === (string) $reviewer->getKey()) {
            throw new AuthorizationException('A requestor cannot review their own assignment request.');
        }

        $manageable = $request->getRelationValue('manageable');

        if (! $manageable instanceof Model) {
            throw new RuntimeException('The assignment request must resolve its manageable model before review.');
        }

        if (! $this->canReview($manageable, $reviewer)) {
            throw new AuthorizationException('The reviewer is not authorized to review this assignment request.');
        }
    }

    private function canReview(Model $manageable, Model $reviewer): bool
    {
        $eventClass = ModelResolver::eventClass();

        if ($manageable instanceof $eventClass && Gate::forUser($reviewer)->allows('update', $manageable)) {
            return true;
        }

        if (! OwnerScopeConfigFactory::forModelClass($eventClass)->enabled) {
            return true;
        }

        if ($manageable instanceof CanManageEventsFor) {
            return $manageable->canManageEventsFor($reviewer, 'update', $manageable);
        }

        $owner = $manageable->getRelationValue('owner');

        if ($owner instanceof Model
            && $owner->getMorphClass() === $reviewer->getMorphClass()
            && (string) $owner->getKey() === (string) $reviewer->getKey()) {
            return true;
        }

        return EventManagementAssignment::query()
            ->where('manageable_type', $manageable->getMorphClass())
            ->where('manageable_id', $manageable->getKey())
            ->where('manager_type', $reviewer->getMorphClass())
            ->where('manager_id', $reviewer->getKey())
            ->exists();
    }
}
