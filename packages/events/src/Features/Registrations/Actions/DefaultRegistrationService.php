<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Events\Contracts\EventRegistrationScopeResolver;
use AIArmada\Events\Contracts\RegistrationServiceInterface;
use AIArmada\Events\Data\EventWelcomeNotificationData;
use AIArmada\Events\Events\EventRegistrationApproved;
use AIArmada\Events\Events\EventRegistrationCancelled;
use AIArmada\Events\Events\EventRegistrationCompleted;
use AIArmada\Events\Events\EventRegistrationCreated;
use AIArmada\Events\Events\EventRegistrationRefunded;
use AIArmada\Events\Events\EventRegistrationRefundPending;
use AIArmada\Events\Events\EventRegistrationRefundRestored;
use AIArmada\Events\Events\EventRegistrationRejected;
use AIArmada\Events\Events\EventRegistrationWaitlisted;
use AIArmada\Events\Exceptions\EventCapacityExceededException;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationAnswer;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationItem;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationParticipant;
use AIArmada\Events\Features\Registrations\Queries\RegistrationCapacityQuery;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\Cancelled;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\CheckedIn;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\Completed;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\Confirmed;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\NoShow;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\Pending;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\Refunded;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\RefundPending;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\RegistrationStatus as RegistrationStatusState;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\Rejected;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\Waitlisted;
use AIArmada\Events\Notifications\EventWelcomeNotification;
use AIArmada\Events\Platform\EventScopeWriteLock;
use AIArmada\Events\Platform\EventTicketScope;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final class DefaultRegistrationService implements RegistrationServiceInterface
{
    public const int MAX_CHILDREN_PER_REGISTRATION = 1000;

    private const int BULK_INSERT_CHUNK_SIZE = 50;

    public function __construct(
        private readonly CatalogApi $catalog,
        private readonly EventScopeWriteLock $scopeLock,
        private readonly EventRegistrationScopeResolver $scopeResolver,
        private readonly RegistrationCapacityQuery $capacity,
    ) {}

    public function register(array $data): string
    {
        if (($data['event_id'] ?? null) === null || $data['event_id'] === '') {
            throw new InvalidArgumentException('An event_id is required to create a registration.');
        }

        $connection = $this->connection();

        $created = $connection->transaction(function () use ($data): EventRegistrationCreated {
            $event = EventWriteGuard::findOrFail($data['event_id'], lockForUpdate: true);

            if ($event->getConnection() !== $this->connection()) {
                throw new InvalidArgumentException('Event and registrations must share a database connection.');
            }

            $this->validateScopeLinkage($data);
            $this->validateRegistrationFields($data);
            $this->validateItems($data);
            $this->validateParticipants($data);
            $this->validateAnswers($data['answers'] ?? null, 'answers');

            $registrationClass = ModelResolver::registrationClass();
            $initialStatus = $data['status'] ?? Pending::class;

            if (! is_string($initialStatus) && ! $initialStatus instanceof RegistrationStatusState) {
                throw new InvalidArgumentException('The registration status must be a state name or state class.');
            }

            /** @var EventRegistration $registration */
            $registration = new $registrationClass;
            $registration->fill(Arr::except($data, [
                'id',
                'created_at',
                'updated_at',
                'owner_type',
                'owner_id',
                'items',
                'participants',
                'answers',
                'status',
                'registered_at',
                'approved_at',
                'completed_at',
                'cancelled_at',
                'rejected_at',
                'waitlisted_at',
                'refund_pending_at',
                'refunded_at',
                'expired_at',
                'last_state_change_at',
            ]));
            $registration->initializeStatus($initialStatus);

            if (! $registration->save()) {
                throw new RuntimeException('Registration creation was vetoed.');
            }

            $scopeFields = $registration->scopeFields();

            if (isset($data['participants'])) {
                foreach ($data['participants'] as $participantData) {
                    $participantAnswers = is_array($participantData['answers'] ?? null)
                        ? $participantData['answers']
                        : [];
                    $participantFields = array_merge(
                        Arr::except($participantData, [
                            'id',
                            'event_registration_id',
                            'event_id',
                            'created_at',
                            'updated_at',
                            'owner_type',
                            'owner_id',
                            'email',
                            'phone',
                            'company',
                            'answers',
                        ]),
                        $this->participantScopeFields($participantData, $scopeFields),
                    );
                    $participant = $registration->participants()->create($participantFields);

                    $this->syncParticipantContactMethods($participant, $participantData);
                    $this->bulkInsertParticipantAnswers($participant, $registration, $participantAnswers, $scopeFields);
                }
            }

            if (isset($data['items'])) {
                $itemRows = [];

                foreach ($data['items'] as $itemData) {
                    $itemRows[] = array_merge(
                        Arr::except($itemData, [
                            'id',
                            'event_registration_id',
                            'event_id',
                            'event_occurrence_id',
                            'event_session_id',
                        ]),
                        $scopeFields,
                    );
                }

                $this->bulkInsertChildren($registration->items(), $itemRows);
            }

            if (isset($data['answers'])) {
                $participantIds = array_map(
                    static fn (mixed $id): string => (string) $id,
                    $registration->participants()->pluck('id')->all()
                );
                $answerRows = [];

                foreach ($data['answers'] as $answerData) {
                    $participantId = $answerData['event_registration_participant_id'] ?? null;

                    if ($participantId !== null) {
                        $this->assertParticipantBelongsToRegistration($participantIds, $participantId);
                    }

                    $answerRows[] = array_merge(
                        Arr::except($answerData, [
                            'id',
                            'event_registration_id',
                            'event_id',
                            'event_occurrence_id',
                            'event_session_id',
                        ]),
                        $scopeFields,
                    );
                }

                $this->bulkInsertChildren($registration->answers(), $answerRows);
            }

            return $this->registrationCreated($registration, $event);
        });

        event($created);

        return $created->registrationId;
    }

    public function approve(string $registrationId, mixed $actor = null): void
    {
        $this->connection()->transaction(function () use ($registrationId): void {
            $registrationClass = ModelResolver::registrationClass();
            $scopeProbe = $registrationClass::query()->whereKey($registrationId)->firstOrFail();

            if (! $scopeProbe instanceof EventRegistration) {
                throw new LogicException('The configured registration model must extend EventRegistration.');
            }

            $this->lockRegistrationScope($scopeProbe);
            $registration = $this->lockedRegistration($registrationId);

            if ($registration->status instanceof Confirmed) {
                if ($registration->approved_at === null) {
                    $registration->transitionStatus(Confirmed::class);
                    $this->persistIfDirty($registration);
                }

                return;
            }

            $previousStatus = $registration->status;
            $blockingStatuses = config(
                'events.lifecycle.registration.capacity_blocking_statuses',
                EventRegistration::CAPACITY_BLOCKING_STATUSES,
            );

            if (! in_array($previousStatus->getValue(), $blockingStatuses, true)) {
                $this->assertApprovalCapacity($registration);
            }

            $registration->transitionStatus(
                Confirmed::class,
                overwriteLifecycleTimestamp: ! $previousStatus instanceof RefundPending,
            );

            if ($registration->status->getValue() === 'confirmed' && $registration->waitlisted_at !== null) {
                $registration->waitlisted_at = null;
            }

            if ($previousStatus instanceof RefundPending) {
                $registration->refund_pending_at = null;
                $metadata = $registration->metadata ?? [];
                Arr::forget($metadata, 'refund.original_status');

                if (($metadata['refund'] ?? null) === []) {
                    unset($metadata['refund']);
                }

                $registration->metadata = $metadata === [] ? null : $metadata;
            }

            $this->persistIfDirty($registration);

            $welcome = $this->buildWelcomeNotification($registration);
            $owner = OwnerContext::resolve();
            $approved = new EventRegistrationApproved(
                (string) $registration->getKey(),
                (string) $registration->event_id,
                $this->nullableString($registration->getAttribute('registrant_type')),
                $this->nullableString($registration->getAttribute('registrant_id')),
            );

            $registration->getConnection()->afterCommit(static function () use ($approved, $owner, $welcome): void {
                OwnerContext::withOwner($owner, static function () use ($approved, $welcome): void {
                    event($approved);

                    if ($welcome !== null) {
                        Notification::route('mail', $welcome['recipient'])->notify($welcome['notification']);
                    }
                });
            });
        });
    }

    public function cancel(string $registrationId, ?string $reason = null, mixed $actor = null): void
    {
        $this->connection()->transaction(function () use ($registrationId, $reason): void {
            $registration = $this->lockedRegistration($registrationId);

            if ($registration->status instanceof Cancelled) {
                if ($registration->cancelled_at === null) {
                    $registration->status_reason = $reason;
                    $registration->transitionStatus(Cancelled::class);
                    $this->persistIfDirty($registration);
                }

                return;
            }

            $registration->status_reason = $reason;
            $registration->transitionStatus(Cancelled::class);
            $this->persistIfDirty($registration);

            $this->dispatchAfterCommit($registration, new EventRegistrationCancelled(
                (string) $registration->getKey(),
                (string) $registration->event_id,
                $this->nullableString($registration->getAttribute('registrant_type')),
                $this->nullableString($registration->getAttribute('registrant_id')),
                $reason,
            ));
        });
    }

    public function reject(string $registrationId, string $reason, mixed $actor = null): void
    {
        $this->connection()->transaction(function () use ($registrationId, $reason): void {
            $registration = $this->lockedRegistration($registrationId);

            if ($registration->status instanceof Rejected) {
                if ($registration->rejected_at === null) {
                    $registration->status_reason = $reason;
                    $registration->transitionStatus(Rejected::class);
                    $this->persistIfDirty($registration);
                }

                return;
            }

            $registration->status_reason = $reason;
            $registration->transitionStatus(Rejected::class);
            $this->persistIfDirty($registration);

            $this->dispatchAfterCommit($registration, new EventRegistrationRejected(
                (string) $registration->getKey(),
                (string) $registration->event_id,
                $reason,
                $this->nullableString($registration->getAttribute('registrant_type')),
                $this->nullableString($registration->getAttribute('registrant_id')),
            ));
        });
    }

    public function waitlist(string $registrationId): void
    {
        $this->connection()->transaction(function () use ($registrationId): void {
            $registration = $this->lockedRegistration($registrationId);

            if ($registration->status instanceof Waitlisted) {
                if ($registration->waitlisted_at === null) {
                    $registration->transitionStatus(Waitlisted::class);
                    $this->persistIfDirty($registration);
                }

                return;
            }

            $registration->transitionStatus(Waitlisted::class);
            $this->persistIfDirty($registration);

            $this->dispatchAfterCommit($registration, new EventRegistrationWaitlisted(
                (string) $registration->getKey(),
                (string) $registration->event_id,
            ));
        });
    }

    public function complete(string $registrationId): void
    {
        $this->connection()->transaction(function () use ($registrationId): void {
            $registration = $this->lockedRegistration($registrationId);

            if ($registration->status instanceof Completed) {
                if ($registration->completed_at === null) {
                    $registration->transitionStatus(Completed::class);
                    $this->persistIfDirty($registration);
                }

                return;
            }

            $registration->transitionStatus(Completed::class);
            $this->persistIfDirty($registration);

            $this->dispatchAfterCommit($registration, new EventRegistrationCompleted(
                (string) $registration->getKey(),
                (string) $registration->event_id,
            ));
        });
    }

    public function refund(string $registrationId, ?string $reason = null): void
    {
        $this->connection()->transaction(function () use ($registrationId, $reason): void {
            $registration = $this->lockedRegistration($registrationId);

            if ($registration->status instanceof Refunded) {
                if ($registration->refunded_at === null) {
                    $registration->status_reason = $reason;
                    $registration->transitionStatus(Refunded::class);
                    $this->persistIfDirty($registration);
                }

                return;
            }

            $registration->refund_pending_at = null;
            $registration->status_reason = $reason;
            $registration->transitionStatus(Refunded::class);
            $this->persistIfDirty($registration);

            $this->dispatchAfterCommit($registration, new EventRegistrationRefunded(
                (string) $registration->getKey(),
                (string) $registration->event_id,
                $this->nullableString($registration->getAttribute('registrant_type')),
                $this->nullableString($registration->getAttribute('registrant_id')),
                $reason,
            ));
        });
    }

    public function markRefundPending(string $registrationId, ?string $reason = null): void
    {
        $this->connection()->transaction(function () use ($registrationId, $reason): void {
            $registration = $this->lockedRegistration($registrationId);

            if ($registration->status instanceof RefundPending) {
                if ($registration->refund_pending_at === null) {
                    $registration->transitionStatus(RefundPending::class);
                    $this->persistIfDirty($registration);
                }

                return;
            }

            $metadata = $registration->metadata ?? [];
            $metadata['refund']['original_status'] = $registration->status->getValue();

            $registration->status_reason = $reason;
            $registration->metadata = $metadata;
            $registration->transitionStatus(RefundPending::class);
            $this->persistIfDirty($registration);

            $this->dispatchAfterCommit($registration, new EventRegistrationRefundPending(
                (string) $registration->getKey(),
                (string) $registration->event_id,
                $reason,
            ));
        });
    }

    public function restoreFromRefundPending(string $registrationId, ?string $reason = null): void
    {
        $this->connection()->transaction(function () use ($registrationId, $reason): void {
            $registration = $this->lockedRegistration($registrationId);

            if (! $registration->status instanceof RefundPending) {
                return;
            }

            $originalStatus = data_get($registration->metadata ?? [], 'refund.original_status', 'confirmed');
            $targetState = match ($originalStatus) {
                'checked_in' => CheckedIn::class,
                'no_show' => NoShow::class,
                'completed' => Completed::class,
                default => Confirmed::class,
            };

            $metadata = $registration->metadata ?? [];
            Arr::forget($metadata, 'refund.original_status');

            $registration->status_reason = $reason;
            $registration->metadata = $metadata;
            $registration->refund_pending_at = null;
            $registration->transitionStatus($targetState, overwriteLifecycleTimestamp: false);
            $this->persistIfDirty($registration);

            $this->dispatchAfterCommit($registration, new EventRegistrationRefundRestored(
                (string) $registration->getKey(),
                (string) $registration->event_id,
                $reason,
            ));
        });
    }

    public function createFromOrderItem(array $orderItemData): void
    {
        if (($orderItemData['event_id'] ?? null) === null || $orderItemData['event_id'] === '') {
            throw new InvalidArgumentException('An event_id is required to create a registration.');
        }

        $event = EventWriteGuard::findOrFail($orderItemData['event_id']);

        $this->validateScopeLinkage($orderItemData);
        $this->validateOrderItemRegistration($orderItemData);

        $this->connection()->transaction(function () use ($orderItemData, $event): void {
            $registrationClass = ModelResolver::registrationClass();
            /** @var EventRegistration $registration */
            $registration = new $registrationClass;
            $registration->fill([
                'event_id' => $orderItemData['event_id'],
                'event_occurrence_id' => $orderItemData['event_occurrence_id'] ?? null,
                'event_session_id' => $orderItemData['event_session_id'] ?? null,
                'registrant_type' => $orderItemData['registrant_type'] ?? null,
                'registrant_id' => $orderItemData['registrant_id'] ?? null,
                'registration_type' => $orderItemData['registration_type'] ?? 'standard',
                'source' => 'order',
                'total_participants' => $orderItemData['quantity'] ?? 1,
                'total_amount' => $orderItemData['total_price'] ?? 0,
                'currency' => $orderItemData['currency'] ?? config('events.defaults.currency', 'MYR'),
                'external_order_id' => $orderItemData['order_id'] ?? null,
                'external_order_type' => $orderItemData['order_type'] ?? null,
            ]);
            $registration->initializeStatus(Pending::class);
            if (! $registration->save()) {
                throw new RuntimeException('Registration creation was vetoed.');
            }

            $this->dispatchAfterCommit($registration, $this->registrationCreated($registration, $event));
        });
    }

    private function registrationCreated(EventRegistration $registration, Model $event): EventRegistrationCreated
    {
        return new EventRegistrationCreated(
            (string) $registration->getKey(),
            (string) $registration->event_id,
            $this->nullableString($registration->getAttribute('registrant_type')),
            $this->nullableString($registration->getAttribute('registrant_id')),
            $this->nullableString($event->getAttribute('owner_type')),
            $this->nullableString($event->getAttribute('owner_id')),
            CarbonImmutable::instance($registration->created_at ?? throw new LogicException('Registration creation timestamp is missing.')),
        );
    }

    /**
     * @param  array<string, mixed>  $orderItemData
     */
    private function validateOrderItemRegistration(array $orderItemData): void
    {
        $this->assertNullOrNonEmptyString($orderItemData['registration_type'] ?? null, 'registration_type', 64);
        $this->assertNullOrNonEmptyString($orderItemData['currency'] ?? null, 'currency', 16);
        $this->assertNullOrNonEmptyString($orderItemData['order_id'] ?? null, 'order_id', 64);

        if (array_key_exists('quantity', $orderItemData) && $orderItemData['quantity'] !== null) {
            $this->assertPositiveInt($orderItemData['quantity'], 'quantity');
        }

        if (array_key_exists('total_price', $orderItemData) && $orderItemData['total_price'] !== null) {
            $this->assertNonNegativeInt($orderItemData['total_price'], 'total_price');
        }

        $this->validateMorphPair(
            $orderItemData['registrant_type'] ?? null,
            $orderItemData['registrant_id'] ?? null,
            'registrant',
            true,
        );
    }

    private function connection(): Connection
    {
        $registrationClass = ModelResolver::registrationClass();

        return (new $registrationClass)->getConnection();
    }

    private function lockRegistrationScope(EventRegistration $registration): void
    {
        [$scopeClass, $scopeId] = match (true) {
            $registration->event_session_id !== null => [ModelResolver::sessionClass(), (string) $registration->event_session_id],
            $registration->event_occurrence_id !== null => [ModelResolver::occurrenceClass(), (string) $registration->event_occurrence_id],
            default => [ModelResolver::eventClass(), (string) $registration->event_id],
        };

        $scope = $scopeClass::query()->whereKey($scopeId)->firstOrFail();

        $this->scopeLock->handle($scope);
    }

    private function assertApprovalCapacity(EventRegistration $registration): void
    {
        $scopeRef = match (true) {
            $registration->event_session_id !== null => ['session', (string) $registration->event_session_id],
            $registration->event_occurrence_id !== null => ['occurrence', (string) $registration->event_occurrence_id],
            default => ['event', (string) $registration->event_id],
        };

        $scope = $this->scopeResolver->resolve($scopeRef[0], $scopeRef[1]);
        $remaining = $this->capacity->remaining(
            eventId: $scope->eventId,
            occurrenceId: $scope->occurrenceId,
            sessionId: $scope->sessionId,
            capacity: $scope->capacity,
        );
        $seatsRequired = max(1, (int) $registration->total_participants);

        if ($remaining !== null && $remaining < $seatsRequired) {
            throw new EventCapacityExceededException(sprintf(
                'The event scope does not have enough capacity to approve registration %s.',
                (string) $registration->getKey(),
            ));
        }
    }

    private function dispatchAfterCommit(EventRegistration $registration, object $event): void
    {
        $owner = OwnerContext::resolve();

        $registration->getConnection()->afterCommit(static function () use ($owner, $event): void {
            OwnerContext::withOwner($owner, static fn () => event($event));
        });
    }

    private function lockedRegistration(string $registrationId): EventRegistration
    {
        $registrationClass = ModelResolver::registrationClass();

        /** @var EventRegistration $registration */
        $registration = $registrationClass::query()
            ->whereKey($registrationId)
            ->lockForUpdate()
            ->firstOrFail();

        EventWriteGuard::findOrFail((string) $registration->event_id);

        return $registration;
    }

    private function persistIfDirty(EventRegistration $registration): void
    {
        if ($registration->isDirty()) {
            $registration->save();
        }
    }

    /**
     * @return array{notification: EventWelcomeNotification, recipient: array<string, string>|string}|null
     */
    private function buildWelcomeNotification(EventRegistration $registration): ?array
    {
        if (! (bool) config('events.notifications.welcome.enabled', true)) {
            return null;
        }

        $eventId = (string) $registration->event_id;
        $scope = $this->catalog->describeScope('event', $eventId);
        $owner = $this->catalog->eventOwnerRef($eventId);

        $data = new EventWelcomeNotificationData(
            registrationId: (string) $registration->getKey(),
            registrationNo: (string) $registration->registration_no,
            eventName: $scope->title ?? (string) config('events.notifications.welcome.event_name', 'Event'),
            brandName: (string) config('events.notifications.welcome.brand_name', config('app.name', 'Events')),
            fromAddress: (string) config('events.notifications.welcome.from_address', config('mail.from.address', 'hello@example.com')),
            fromName: (string) config('events.notifications.welcome.from_name', config('mail.from.name', 'Events')),
            ownerType: $owner?->type,
            ownerId: $owner?->id,
        );

        $notification = new EventWelcomeNotification($data);
        $recipient = $registration->routeNotificationForMail($notification);

        if ($recipient === null) {
            return null;
        }

        return ['notification' => $notification, 'recipient' => $recipient];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function validateScopeLinkage(array $data): void
    {
        $eventId = (string) $data['event_id'];

        if (($data['event_occurrence_id'] ?? null) !== null) {
            $occurrenceClass = ModelResolver::occurrenceClass();
            $occurrence = $occurrenceClass::query()->whereKey($data['event_occurrence_id'])->first();

            if (! $occurrence instanceof Model || (string) $occurrence->getAttribute('event_id') !== $eventId) {
                throw new InvalidArgumentException('The selected occurrence does not belong to the selected event.');
            }
        }

        if (($data['event_session_id'] ?? null) !== null) {
            $sessionClass = ModelResolver::sessionClass();
            $session = $sessionClass::query()->whereKey($data['event_session_id'])->first();

            if (! $session instanceof Model || (string) $session->getAttribute('event_id') !== $eventId) {
                throw new InvalidArgumentException('The selected session does not belong to the selected event.');
            }

            if (($data['event_occurrence_id'] ?? null) !== null
                && (string) $session->getAttribute('event_occurrence_id') !== (string) $data['event_occurrence_id']) {
                throw new InvalidArgumentException('The selected session does not belong to the selected event occurrence.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function validateRegistrationFields(array $data): void
    {
        $this->assertNullOrNonEmptyString($data['registration_no'] ?? null, 'registration_no', 64);
        $this->assertNullOrNonEmptyString($data['registration_type'] ?? null, 'registration_type', 64);
        $this->assertNullOrNonEmptyString($data['source'] ?? null, 'source', 64);
        $this->assertNullOrNonEmptyString($data['currency'] ?? null, 'currency', 16);
        $this->assertNullOrNonEmptyString($data['payment_status'] ?? null, 'payment_status', 64);
        $this->assertNullOrNonEmptyString($data['external_order_id'] ?? null, 'external_order_id', 64);
        $this->assertNullOrNonEmptyString($data['idempotency_key'] ?? null, 'idempotency_key', 255);

        if (array_key_exists('total_participants', $data) && $data['total_participants'] !== null) {
            $this->assertPositiveInt($data['total_participants'], 'total_participants');
        }

        if (array_key_exists('total_amount', $data) && $data['total_amount'] !== null) {
            $this->assertNonNegativeInt($data['total_amount'], 'total_amount');
        }

        foreach (['status_reason', 'notes'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null && ! is_string($data[$field])) {
                throw new InvalidArgumentException(sprintf('The registration %s must be a string.', $field));
            }
        }

        if (array_key_exists('is_bundle_root', $data) && ! is_bool($data['is_bundle_root']) && ! in_array($data['is_bundle_root'], [0, 1], true)) {
            throw new InvalidArgumentException('The registration is_bundle_root flag must be a boolean.');
        }

        foreach (['pass_entitlements', 'metadata'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null && ! is_array($data[$field])) {
                throw new InvalidArgumentException(sprintf('The registration %s must be an array.', $field));
            }
        }

        if (($data['external_order_type'] ?? null) !== null) {
            $this->resolveModelClass($data['external_order_type'], 'external_order_type');
        }

        $this->validateMorphPair($data['registrant_type'] ?? null, $data['registrant_id'] ?? null, 'registrant', true);

        if (($data['parent_registration_id'] ?? null) !== null) {
            $registrationClass = ModelResolver::registrationClass();
            $parent = $registrationClass::query()->whereKey($data['parent_registration_id'])->first();

            if (! $parent instanceof Model || (string) $parent->getAttribute('event_id') !== (string) $data['event_id']) {
                throw new InvalidArgumentException('The parent registration does not belong to the selected event.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function validateItems(array $data): void
    {
        if (! array_key_exists('items', $data) || $data['items'] === null) {
            return;
        }

        if (! is_array($data['items'])) {
            throw new InvalidArgumentException('Registration items must be an array.');
        }

        if (count($data['items']) > self::MAX_CHILDREN_PER_REGISTRATION) {
            throw new InvalidArgumentException(sprintf(
                'A registration may not carry more than %d items.',
                self::MAX_CHILDREN_PER_REGISTRATION,
            ));
        }

        $ticketTypeIds = [];

        foreach ($data['items'] as $itemData) {
            if (! is_array($itemData)) {
                throw new InvalidArgumentException('Each registration item must be an array.');
            }

            if (($itemData['ticket_type_id'] ?? null) !== null) {
                $ticketTypeIds[] = $itemData['ticket_type_id'];
            }
        }

        $ticketTypes = TicketType::query()
            ->whereIn('id', array_unique($ticketTypeIds))
            ->get()
            ->keyBy(fn (TicketType $ticketType): string => (string) $ticketType->getKey());

        foreach ($data['items'] as $itemData) {
            $ticketTypeId = $itemData['ticket_type_id'] ?? null;

            if ($ticketTypeId === null || $ticketTypeId === '') {
                throw new InvalidArgumentException('Each registration item must reference a ticket type.');
            }

            $ticketType = $ticketTypes->get((string) $ticketTypeId);

            if (! $ticketType instanceof TicketType) {
                throw new InvalidArgumentException('The selected ticket type does not exist or is not visible in this owner scope.');
            }

            $ticketType->loadMissing('ticketable');
            $ticketEvent = EventTicketScope::event($ticketType);

            if ($ticketEvent === null || (string) $ticketEvent->getKey() !== (string) $data['event_id']) {
                throw new InvalidArgumentException('Registration items must reference a ticket type that belongs to the same event.');
            }

            if (array_key_exists('quantity', $itemData) && $itemData['quantity'] !== null) {
                $this->assertPositiveInt($itemData['quantity'], 'items.quantity');
            }

            if (array_key_exists('unit_price', $itemData) && $itemData['unit_price'] !== null) {
                $this->assertNonNegativeInt($itemData['unit_price'], 'items.unit_price');
            }

            if (array_key_exists('total_price', $itemData) && $itemData['total_price'] !== null) {
                $this->assertNonNegativeInt($itemData['total_price'], 'items.total_price');
            }

            $this->assertNullOrNonEmptyString($itemData['currency'] ?? null, 'items.currency', 16);
            $this->assertNullOrNonEmptyString($itemData['status'] ?? null, 'items.status', 32);
            $this->assertNullOrNonEmptyString($itemData['external_order_item_id'] ?? null, 'items.external_order_item_id', 64);

            if (($itemData['external_order_item_type'] ?? null) !== null) {
                $this->resolveModelClass($itemData['external_order_item_type'], 'items.external_order_item_type');
            }

            if (array_key_exists('metadata', $itemData) && $itemData['metadata'] !== null && ! is_array($itemData['metadata'])) {
                throw new InvalidArgumentException('Registration item metadata must be an array.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function validateParticipants(array $data): void
    {
        if (! array_key_exists('participants', $data) || $data['participants'] === null) {
            return;
        }

        if (! is_array($data['participants'])) {
            throw new InvalidArgumentException('Registration participants must be an array.');
        }

        if (count($data['participants']) > self::MAX_CHILDREN_PER_REGISTRATION) {
            throw new InvalidArgumentException(sprintf(
                'A registration may not carry more than %d participants.',
                self::MAX_CHILDREN_PER_REGISTRATION,
            ));
        }

        foreach ($data['participants'] as $participantData) {
            if (! is_array($participantData)) {
                throw new InvalidArgumentException('Each registration participant must be an array.');
            }

            $this->assertNullOrNonEmptyString($participantData['name'] ?? null, 'participants.name', 255);
            $this->assertNullOrNonEmptyString($participantData['relationship_to_registrant'] ?? null, 'participants.relationship_to_registrant', 255);
            $this->assertNullOrNonEmptyString($participantData['gender'] ?? null, 'participants.gender', 64);
            $this->assertNullOrNonEmptyString($participantData['status'] ?? null, 'participants.status', 32);
            $this->assertNullOrNonEmptyString($participantData['phone'] ?? null, 'participants.phone', 64);

            $email = $this->cleanString($participantData['email'] ?? null);

            if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new InvalidArgumentException('Each participant email must be a valid email address.');
            }

            if (array_key_exists('age', $participantData) && $participantData['age'] !== null) {
                if (! is_int($participantData['age']) || $participantData['age'] < 0 || $participantData['age'] > 150) {
                    throw new InvalidArgumentException('Each participant age must be an integer between 0 and 150.');
                }
            }

            foreach (['is_primary', 'is_purchaser'] as $flag) {
                if (array_key_exists($flag, $participantData) && ! is_bool($participantData[$flag]) && ! in_array($participantData[$flag], [0, 1], true)) {
                    throw new InvalidArgumentException(sprintf('The participant %s flag must be a boolean.', $flag));
                }
            }

            if (array_key_exists('notes', $participantData) && $participantData['notes'] !== null && ! is_string($participantData['notes'])) {
                throw new InvalidArgumentException('Participant notes must be a string.');
            }

            if (array_key_exists('metadata', $participantData) && $participantData['metadata'] !== null && ! is_array($participantData['metadata'])) {
                throw new InvalidArgumentException('Participant metadata must be an array.');
            }

            $this->validateMorphPair(
                $participantData['participant_type'] ?? null,
                $participantData['participant_id'] ?? null,
                'participant',
                true,
            );

            $this->validateParticipantScope($participantData, $data);

            if (array_key_exists('answers', $participantData) && $participantData['answers'] !== null) {
                $this->validateAnswers($participantData['answers'], 'participants.answers');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $participantData
     * @param  array<string, mixed>  $registrationData
     */
    private function validateParticipantScope(array $participantData, array $registrationData): void
    {
        $eventId = (string) $registrationData['event_id'];

        foreach (['event_occurrence_id', 'event_session_id'] as $field) {
            if (! array_key_exists($field, $participantData) || $participantData[$field] === null) {
                continue;
            }

            if (! is_string($participantData[$field]) || mb_trim($participantData[$field]) === '') {
                throw new InvalidArgumentException(sprintf('The participant %s must be a non-empty string.', $field));
            }
        }

        $occurrenceId = $this->cleanString($participantData['event_occurrence_id'] ?? null);
        $sessionId = $this->cleanString($participantData['event_session_id'] ?? null);
        $parentOccurrenceId = $this->cleanString($registrationData['event_occurrence_id'] ?? null);
        $parentSessionId = $this->cleanString($registrationData['event_session_id'] ?? null);

        if ($occurrenceId !== null) {
            $occurrenceClass = ModelResolver::occurrenceClass();
            $occurrence = $occurrenceClass::query()
                ->whereKey($occurrenceId)
                ->where('event_id', $eventId)
                ->first();

            if (! $occurrence instanceof Model) {
                throw new InvalidArgumentException('The participant occurrence does not belong to the selected event.');
            }

            if ($parentOccurrenceId !== null && $occurrenceId !== $parentOccurrenceId) {
                throw new InvalidArgumentException('The participant occurrence does not match the registration occurrence.');
            }
        }

        if ($sessionId !== null) {
            $sessionClass = ModelResolver::sessionClass();
            $session = $sessionClass::query()
                ->whereKey($sessionId)
                ->where('event_id', $eventId)
                ->first();

            if (! $session instanceof Model) {
                throw new InvalidArgumentException('The participant session does not belong to the selected event.');
            }

            if ($parentSessionId !== null && $sessionId !== $parentSessionId) {
                throw new InvalidArgumentException('The participant session does not match the registration session.');
            }

            $sessionOccurrenceId = $this->cleanString($session->getAttribute('event_occurrence_id'));

            if ($occurrenceId !== null && $sessionOccurrenceId !== $occurrenceId) {
                throw new InvalidArgumentException('The participant session does not belong to the participant occurrence.');
            }

            if ($occurrenceId === null && $parentOccurrenceId !== null && $sessionOccurrenceId !== $parentOccurrenceId) {
                throw new InvalidArgumentException('The participant session does not belong to the registration occurrence.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $participantData
     * @param  array{event_id: string, event_occurrence_id: string|null, event_session_id: string|null}  $scopeFields
     * @return array{event_id: string, event_occurrence_id: string|null, event_session_id: string|null}
     */
    private function participantScopeFields(array $participantData, array $scopeFields): array
    {
        $occurrenceId = $this->cleanString($participantData['event_occurrence_id'] ?? null);
        $sessionId = $this->cleanString($participantData['event_session_id'] ?? null);

        return [
            'event_id' => $scopeFields['event_id'],
            'event_occurrence_id' => $occurrenceId ?? $scopeFields['event_occurrence_id'],
            'event_session_id' => $sessionId ?? $scopeFields['event_session_id'],
        ];
    }

    private function validateAnswers(mixed $answers, string $field): void
    {
        if ($answers === null) {
            return;
        }

        if (! is_array($answers)) {
            throw new InvalidArgumentException(sprintf('Registration %s must be an array.', $field));
        }

        if (count($answers) > self::MAX_CHILDREN_PER_REGISTRATION) {
            throw new InvalidArgumentException(sprintf(
                'A registration may not carry more than %d answers.',
                self::MAX_CHILDREN_PER_REGISTRATION,
            ));
        }

        foreach ($answers as $answerData) {
            if (! is_array($answerData)) {
                throw new InvalidArgumentException('Each registration answer must be an array.');
            }

            foreach (['field_key', 'question'] as $requiredField) {
                $value = $answerData[$requiredField] ?? null;

                if (! is_string($value) || mb_trim($value) === '') {
                    throw new InvalidArgumentException(sprintf('Each registration answer %s must be a non-empty string.', $requiredField));
                }

                if (mb_strlen($value) > 255) {
                    throw new InvalidArgumentException(sprintf('Each registration answer %s may not exceed 255 characters.', $requiredField));
                }
            }

            if (array_key_exists('answer', $answerData) && $answerData['answer'] !== null && ! is_string($answerData['answer'])) {
                throw new InvalidArgumentException('Each registration answer answer must be a string.');
            }

            foreach (['metadata', 'answer_json'] as $jsonField) {
                if (array_key_exists($jsonField, $answerData) && $answerData[$jsonField] !== null && ! is_array($answerData[$jsonField])) {
                    throw new InvalidArgumentException(sprintf('Registration answer %s must be an array.', $jsonField));
                }
            }
        }
    }

    private function validateMorphPair(mixed $type, mixed $id, string $label, bool $requireExists): void
    {
        if ($type === null && $id === null) {
            return;
        }

        if ($type === null || $id === null || $id === '') {
            throw new InvalidArgumentException(sprintf('The %s type and id must both be present or both be null.', $label));
        }

        $class = $this->resolveModelClass($type, $label . '_type');

        if ($requireExists && ! $class::query()->whereKey($id)->exists()) {
            throw new InvalidArgumentException(sprintf('The selected %s does not exist or is not visible in this owner scope.', $label));
        }
    }

    /**
     * @return class-string<Model>
     */
    private function resolveModelClass(mixed $type, string $field): string
    {
        if (! is_string($type) || $type === '') {
            throw new InvalidArgumentException(sprintf('The %s must be a model class name.', $field));
        }

        $class = Relation::getMorphedModel($type) ?? $type;

        if (! is_a($class, Model::class, true)) {
            throw new InvalidArgumentException(sprintf('The %s must reference an Eloquent model.', $field));
        }

        return $class;
    }

    /**
     * @param  array<int, mixed>  $answersData
     * @param  array<string, mixed>  $scopeFields
     */
    private function bulkInsertParticipantAnswers(
        EventRegistrationParticipant $participant,
        EventRegistration $registration,
        array $answersData,
        array $scopeFields,
    ): void {
        $rows = [];

        foreach ($answersData as $answerData) {
            if (! is_array($answerData)) {
                throw new InvalidArgumentException('Each participant answer must be an array.');
            }

            $rows[] = array_merge(
                Arr::except($answerData, [
                    'id',
                    'event_registration_id',
                    'event_registration_participant_id',
                    'event_id',
                    'event_occurrence_id',
                    'event_session_id',
                ]),
                ['event_registration_id' => $registration->getKey()],
                $scopeFields,
            );
        }

        $this->bulkInsertChildren($participant->answers(), $rows);
    }

    /**
     * Insert child rows in chunks instead of one query per row. Applies the
     * same fill rules, UUIDs, and timestamps a per-row create() would, so the
     * only behavioral difference is the query count. Rows are grouped by
     * column shape so omitted columns keep their database defaults.
     *
     * @param  HasMany<covariant EventRegistrationAnswer|EventRegistrationItem, covariant EventRegistration|EventRegistrationParticipant>  $relation
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function bulkInsertChildren(HasMany $relation, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $now = CarbonImmutable::now();
        $foreignKey = $relation->getForeignKeyName();
        $parentKey = $relation->getParent()->getKey();
        $grouped = [];

        foreach ($rows as $attributes) {
            $model = $relation->getRelated()->newInstance();
            $model->fill($attributes);
            $model->setAttribute($foreignKey, $parentKey);
            $model->setUniqueIds();

            if ($model->usesTimestamps()) {
                $createdAtColumn = $model->getCreatedAtColumn();
                $updatedAtColumn = $model->getUpdatedAtColumn();

                if ($createdAtColumn !== null) {
                    $model->setAttribute($createdAtColumn, $now);
                }

                if ($updatedAtColumn !== null) {
                    $model->setAttribute($updatedAtColumn, $now);
                }
            }

            $columns = array_keys($model->getAttributes());
            sort($columns);
            $signature = implode("\0", $columns);
            $grouped[$signature]['columns'] = $columns;
            $grouped[$signature]['rows'][] = $model->getAttributes();
        }

        foreach ($grouped as $group) {
            $ordered = [];

            foreach ($group['rows'] as $row) {
                $normalized = [];

                foreach ($group['columns'] as $column) {
                    $normalized[$column] = $row[$column];
                }

                $ordered[] = $normalized;
            }

            foreach (array_chunk($ordered, self::BULK_INSERT_CHUNK_SIZE) as $chunk) {
                $relation->getRelated()->newQuery()->insert($chunk);
            }
        }
    }

    /**
     * @param  array<int, string>  $participantIds  Preloaded IDs of this registration's participants.
     */
    private function assertParticipantBelongsToRegistration(array $participantIds, mixed $participantId): void
    {
        if (! in_array((string) $participantId, $participantIds, true)) {
            throw new InvalidArgumentException('The selected answer participant does not belong to this registration.');
        }
    }

    private function assertNullOrNonEmptyString(mixed $value, string $field, int $maxLength): void
    {
        if ($value === null) {
            return;
        }

        if (! is_string($value) || mb_trim($value) === '') {
            throw new InvalidArgumentException(sprintf('The %s must be a non-empty string.', $field));
        }

        if (mb_strlen($value) > $maxLength) {
            throw new InvalidArgumentException(sprintf('The %s may not exceed %d characters.', $field, $maxLength));
        }
    }

    private function assertPositiveInt(mixed $value, string $field): void
    {
        if ((is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value >= 1) {
            return;
        }

        throw new InvalidArgumentException(sprintf('The %s must be a positive integer.', $field));
    }

    private function assertNonNegativeInt(mixed $value, string $field): void
    {
        if ((is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value >= 0) {
            return;
        }

        throw new InvalidArgumentException(sprintf('The %s must be a non-negative integer amount in minor units.', $field));
    }

    /**
     * @param  array<string, mixed>  $participantData
     */
    private function syncParticipantContactMethods(EventRegistrationParticipant $participant, array $participantData): void
    {
        $email = $this->cleanString($participantData['email'] ?? null);

        if ($email !== null) {
            $participant->addContactMethod(new ContactMethodData(
                type: 'email',
                purpose: 'general',
                value: $email,
                isPrimary: true,
            ));
        }

        $phone = $this->cleanString($participantData['phone'] ?? null);

        if ($phone !== null) {
            $participant->addContactMethod(new ContactMethodData(
                type: 'phone',
                purpose: 'general',
                value: $phone,
                countryCode: config('contacting.defaults.country_code', 'MY'),
                isPrimary: true,
            ));
        }
    }

    private function cleanString(mixed $value): ?string
    {
        if ($value === null || ! is_scalar($value)) {
            return null;
        }

        $cleaned = mb_trim((string) $value);

        return $cleaned === '' ? null : $cleaned;
    }

    private function nullableString(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }
}
