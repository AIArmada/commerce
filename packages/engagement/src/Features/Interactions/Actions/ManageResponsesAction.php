<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Actions;

use AIArmada\Engagement\Contracts\CanInteract;
use AIArmada\Engagement\Contracts\EngagementPolicyResolver;
use AIArmada\Engagement\Contracts\Respondable;
use AIArmada\Engagement\Enums\ResponseStatus;
use AIArmada\Engagement\Events\ResponseCancelled;
use AIArmada\Engagement\Events\ResponseChanged;
use AIArmada\Engagement\Events\ResponseCreated;
use AIArmada\Engagement\Features\Interactions\Data\ActorInteractionSelection;
use AIArmada\Engagement\Features\Interactions\Data\RemovedInteractionData;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use AIArmada\Engagement\Features\Interactions\Support\InteractionSnapshotGuard;
use AIArmada\Engagement\Support\EngagementModelGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use RuntimeException;

final readonly class ManageResponsesAction
{
    public function __construct(
        private EngagementPolicyResolver $policy,
    ) {}

    /** @param array<string, mixed> $options */
    public function respond(CanInteract $actor, Respondable $subject, string $responseType, array $options = []): Response
    {
        $this->assertModels($actor, $subject, Respondable::class);

        $responseType = EngagementModelGuard::requiredString($responseType, 'response_type');
        $visibility = EngagementModelGuard::boundedString(
            $options['visibility'] ?? null,
            'visibility',
        );
        $source = EngagementModelGuard::boundedString($options['source'] ?? null, 'source');
        $metadata = EngagementModelGuard::optionalArray($options['metadata'] ?? null, 'metadata');

        $actorIdentity = EngagementModelGuard::identity($actor, 'actor');
        $subjectIdentity = EngagementModelGuard::identity($subject, 'subject');

        try {
            return (new Response)->getConnection()->transaction(function () use ($actor, $subject, $responseType, $visibility, $source, $metadata, $actorIdentity, $subjectIdentity): Response {
                $this->authorize(
                    $this->policy->canRespond($actor, $subject, $responseType),
                    'Responding to this subject is not authorized.',
                );

                $existing = Response::query()->forOwner()
                    ->where('responder_type', $actorIdentity['type'])
                    ->where('responder_id', $actorIdentity['id'])
                    ->where('respondable_type', $subjectIdentity['type'])
                    ->where('respondable_id', $subjectIdentity['id'])
                    ->lockForUpdate()
                    ->first();

                if ($existing instanceof Response && $existing->status !== ResponseStatus::Active) {
                    if (! $existing->update([
                        'response_type' => $responseType,
                        'status' => ResponseStatus::Active,
                        'responded_at' => CarbonImmutable::now(),
                        'visibility' => $visibility ?? $existing->visibility,
                        'changed_at' => null,
                        'cancelled_at' => null,
                    ])) {
                        throw new RuntimeException('Response update was cancelled.');
                    }

                    event(new ResponseCreated(
                        $existing->id,
                        $existing->responder_type,
                        $existing->responder_id,
                        $existing->respondable_type,
                        $existing->respondable_id,
                        $existing->owner_type,
                        $existing->owner_id,
                        $existing->response_type,
                    ));

                    return $existing;
                }

                if ($existing instanceof Response) {
                    if ($existing->response_type === $responseType) {
                        if ($visibility !== null && $existing->visibility !== $visibility) {
                            if (! $existing->update([
                                'visibility' => $visibility,
                                'changed_at' => CarbonImmutable::now(),
                            ])) {
                                throw new RuntimeException('Response update was cancelled.');
                            }

                        }

                        return $existing;
                    }

                    $oldType = $existing->response_type;
                    if (! $existing->update([
                        'response_type' => $responseType,
                        'status' => ResponseStatus::Active,
                        'visibility' => $visibility ?? $existing->visibility,
                        'changed_at' => CarbonImmutable::now(),
                        'cancelled_at' => null,
                        'metadata' => array_merge(
                            (array) $existing->metadata,
                            ['previous_response_type' => $oldType],
                        ),
                    ])) {
                        throw new RuntimeException('Response update was cancelled.');
                    }

                    event(new ResponseChanged(
                        $existing->id,
                        $existing->responder_type,
                        $existing->responder_id,
                        $existing->respondable_type,
                        $existing->respondable_id,
                        $existing->owner_type,
                        $existing->owner_id,
                        $existing->response_type,
                        $oldType,
                    ));

                    return $existing;
                }

                $response = Response::query()->make([
                    'responder_type' => $actorIdentity['type'],
                    'responder_id' => $actorIdentity['id'],
                    'respondable_type' => $subjectIdentity['type'],
                    'respondable_id' => $subjectIdentity['id'],
                    'response_type' => $responseType,
                    'status' => 'active',
                    'visibility' => $visibility ?? EngagementModelGuard::requiredString($subject->defaultResponseVisibility(), 'visibility'),
                    'responded_at' => CarbonImmutable::now(),
                    'source' => $source,
                    'metadata' => $metadata,
                ]);

                if (! $response->save()) {
                    throw new RuntimeException('Response creation was cancelled.');
                }

                event(new ResponseCreated(
                    $response->id,
                    $response->responder_type,
                    $response->responder_id,
                    $response->respondable_type,
                    $response->respondable_id,
                    $response->owner_type,
                    $response->owner_id,
                    $response->response_type,
                ));

                return $response;
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = Response::query()->forOwner()
                ->where('responder_type', $actorIdentity['type'])
                ->where('responder_id', $actorIdentity['id'])
                ->where('respondable_type', $subjectIdentity['type'])
                ->where('respondable_id', $subjectIdentity['id'])
                ->first();

            if ($existing instanceof Response && $existing->status === ResponseStatus::Active && $existing->response_type === $responseType && ($visibility === null || $existing->visibility === $visibility)) {
                return $existing;
            }

            throw $exception;
        }
    }

    /** @param array<string, mixed> $options */
    public function cancelResponse(CanInteract $actor, Respondable $subject, array $options = [], ?string $responseType = null): ?RemovedInteractionData
    {
        $this->assertModels($actor, $subject, Respondable::class);

        $responseType = $responseType === null ? null : EngagementModelGuard::requiredString($responseType, 'response_type');

        $connection = (new Response)->getConnection();

        return $connection->transaction(function () use ($connection, $actor, $subject, $responseType): ?RemovedInteractionData {
            $actorIdentity = EngagementModelGuard::identity($actor, 'actor');
            $subjectIdentity = EngagementModelGuard::identity($subject, 'subject');
            $query = Response::query()->forOwner()
                ->where('responder_type', $actorIdentity['type'])
                ->where('responder_id', $actorIdentity['id'])
                ->where('respondable_type', $subjectIdentity['type'])
                ->where('respondable_id', $subjectIdentity['id'])
                ->where('status', 'active');

            if ($responseType !== null) {
                $query->where('response_type', $responseType);
            }

            $response = $query->lockForUpdate()->first();

            if ($response) {
                if (! $response->update(['status' => 'cancelled', 'cancelled_at' => CarbonImmutable::now()])) {
                    throw new RuntimeException('Response update was cancelled.');
                }

                $event = new ResponseCancelled(
                    $response->id,
                    $response->responder_type,
                    $response->responder_id,
                    $response->respondable_type,
                    $response->respondable_id,
                    $response->owner_type,
                    $response->owner_id,
                    $response->response_type,
                );

                $connection->afterCommit(static function () use ($event): void {
                    event($event);
                });

                return new RemovedInteractionData((string) $response->getKey(), true);
            }

            return null;
        });
    }

    public function detachForActor(Model & CanInteract $actor, ActorInteractionSelection $selection): void
    {
        EngagementModelGuard::assertWritableIdentity($actor, 'actor');

        $connection = (new Response)->getConnection();

        Response::query()->forOwner()->forResponder($actor)
            ->whereIn('respondable_type', $selection->respondableTypes)
            ->when($selection->responseTypes !== [], static fn ($query) => $query->whereIn('response_type', $selection->responseTypes))
            ->lockForUpdate()
            ->eachById(static function (Response $record) use ($connection): void {
                $wasActive = $record->status === ResponseStatus::Active;
                $event = new ResponseCancelled(
                    $record->id,
                    $record->responder_type,
                    $record->responder_id,
                    $record->respondable_type,
                    $record->respondable_id,
                    $record->owner_type,
                    $record->owner_id,
                    $record->response_type,
                );

                if ($record->delete() !== true) {
                    throw new RuntimeException('Interaction deletion failed.');
                }

                if ($wasActive) {
                    $connection->afterCommit(static function () use ($event): void {
                        event($event);
                    });
                }
            });
    }

    /** @param list<array<string, mixed>> $rows */
    public function restoreForActor(Model & CanInteract $actor, ActorInteractionSelection $selection, array $rows): void
    {
        foreach ($rows as $row) {
            $subject = InteractionSnapshotGuard::subject($actor, new Response, $row, 'responder', 'respondable', $selection->respondableTypes, Respondable::class);

            if ($selection->responseTypes !== [] && ! in_array($row['response_type'] ?? null, $selection->responseTypes, true)) {
                throw new InvalidArgumentException('Invalid snapshot response type.');
            }

            if (! $subject instanceof Respondable) {
                continue;
            }

            if (Response::query()->forOwner()->forResponder($actor)
                ->where('respondable_type', $subject->getMorphClass())
                ->where('respondable_id', $subject->getKey())
                ->lockForUpdate()->first() !== null) {
                continue;
            }

            $record = new Response(Arr::only($row, (new Response)->getFillable()));
            $record->setAttribute('id', $row['id']);
            $record->setAttribute('created_at', $row['created_at'] ?? CarbonImmutable::now());
            $record->setAttribute('updated_at', $row['updated_at'] ?? CarbonImmutable::now());

            if (! $record->save()) {
                throw new RuntimeException('Interaction restoration failed.');
            }
        }
    }

    private function assertModels(CanInteract $actor, object $subject, string $subjectContract): void
    {
        EngagementModelGuard::assertContract($actor, CanInteract::class, 'actor');
        EngagementModelGuard::assertContract($subject, $subjectContract, 'subject');
        EngagementModelGuard::assertWritableIdentity($actor, 'actor');
        EngagementModelGuard::assertWritableIdentity($subject, 'subject');
    }

    private function authorize(bool $allowed, string $message): void
    {
        if (! $allowed) {
            throw new AuthorizationException($message);
        }
    }
}
