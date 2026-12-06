<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Governance\Actions;

use AIArmada\Events\Features\Governance\Models\EventSubmission;
use AIArmada\Events\Features\Governance\States\EventModerationStatus\Pending;
use AIArmada\Events\Platform\EventScopeWriteLock;
use AIArmada\Events\Platform\ModelResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final readonly class CreateScopedEventSubmissionAction
{
    public function __construct(private EventScopeWriteLock $lock) {}

    /** @param array<string, mixed> $data */
    public function handle(Model $scope, ?Model $submitter, array $data): EventSubmission
    {
        $class = ModelResolver::submissionClass();
        $connection = $scope->getConnection();

        if ((new $class)->getConnection() !== $connection || ($submitter !== null && $submitter->getConnection() !== $connection)) {
            throw new RuntimeException('Event submission requires a shared database connection.');
        }

        if (! $scope->exists || ($submitter !== null && ! $submitter->exists)) {
            throw new InvalidArgumentException('Event submission requires persisted scope and submitter identities.');
        }

        return $connection->transaction(function () use ($scope, $submitter, $data, $class): EventSubmission {
            $resolved = $this->lock->handle($scope);

            if ($submitter !== null && ! $submitter->newQuery()->whereKey($submitter->getKey())->exists()) {
                throw new InvalidArgumentException('The event submitter is unavailable.');
            }

            $submission = new $class;

            if (! $submission instanceof EventSubmission) {
                throw new RuntimeException('The configured submission model must extend EventSubmission.');
            }

            if (! $submission->fill([
                'event_id' => $resolved['event_id'],
                'event_occurrence_id' => $resolved['occurrence_id'],
                'event_session_id' => $resolved['session_id'],
                'status' => Pending::class,
                'submitted_at' => CarbonImmutable::now(),
                'submission_data' => $data,
                'submitter_type' => $submitter?->getMorphClass(),
                'submitter_id' => $submitter?->getKey(),
            ])->save()) {
                throw new RuntimeException('Event submission persistence was cancelled.');
            }

            return $submission;
        });
    }
}
