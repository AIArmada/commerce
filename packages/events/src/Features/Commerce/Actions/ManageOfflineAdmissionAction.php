<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Actions;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionParticipantInput;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionPaymentMethod;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionPaymentState;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionReceipt;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionRecordedData;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionRecorder;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionService;
use AIArmada\Events\Features\Registrations\Api\RegistrationsApi;
use AIArmada\Events\Features\Registrations\Api\RegistrationSummary;
use AIArmada\Events\Platform\EventTicketScope;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Orders\Contracts\OrderAdministration;
use AIArmada\Orders\Contracts\OrderFulfillment;
use AIArmada\Orders\Contracts\OrderMetadataWriter;
use AIArmada\Orders\Contracts\OrderPaymentConfirmation;
use AIArmada\Orders\Contracts\OrderServiceInterface;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Orders\Models\OrderPayment;
use AIArmada\Orders\States\Canceled;
use AIArmada\Orders\States\Completed;
use AIArmada\Orders\States\Fraud;
use AIArmada\Orders\States\PendingPayment;
use AIArmada\Orders\States\Processing;
use AIArmada\Orders\States\Refunded;
use AIArmada\Orders\States\Returned;
use AIArmada\Ticketing\Enums\TicketTypeStatus;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final readonly class ManageOfflineAdmissionAction implements OfflineAdmissionService
{
    public function __construct(
        private CatalogApi $catalog,
        private RegistrationsApi $registrationsApi,
        private OrderServiceInterface $orders,
        private OrderPaymentConfirmation $payments,
        private OrderFulfillment $fulfillment,
        private OrderMetadataWriter $metadata,
        private OrderAdministration $administration,
        private CreateRegistrationsFromOrderAction $registrations,
        private IssueEventRegistrationPassesAction $issuePasses,
        private SyncEventOrderRegistrationsAction $sync,
        private TicketTypeApi $ticketTypes,
        private ?OfflineAdmissionRecorder $recorder = null,
    ) {}

    public function issue(
        string $eventId,
        string $ticketTypeId,
        OfflineAdmissionParticipantInput $participant,
        Authenticatable $actor,
        string $requestId,
        OfflineAdmissionPaymentState $paymentState,
        OfflineAdmissionPaymentMethod $method,
        ?string $paymentReference = null,
        ?string $notes = null,
        ?string $evidenceFingerprint = null,
    ): OfflineAdmissionReceipt {
        if (! $actor instanceof Model) {
            throw new InvalidArgumentException('A persisted admission actor is required.');
        }

        $this->assertUuid($requestId);

        if ($evidenceFingerprint !== null && preg_match('/^[a-f0-9]{64}$/D', $evidenceFingerprint) !== 1) {
            throw new InvalidArgumentException('Invalid offline admission evidence fingerprint.');
        }

        $this->authorize($eventId, $actor);
        $this->assertUuid($ticketTypeId);

        if ($method === OfflineAdmissionPaymentMethod::Complimentary && $paymentState !== OfflineAdmissionPaymentState::Confirmed) {
            throw new InvalidArgumentException('Choose a valid offline payment state.');
        }

        $participant = $participant->toArray();
        $fingerprint = $this->requestFingerprint($eventId, $ticketTypeId, $participant, $actor, $paymentState, $method, $paymentReference, $notes, $evidenceFingerprint);
        $intakeId = hash('sha256', $eventId . '|' . $actor->getMorphClass() . '|' . $actor->getKey() . '|' . $requestId);
        $connection = $this->connection();
        $receipt = $connection->transaction(function () use ($eventId, $ticketTypeId, $participant, $actor, $paymentState, $method, $paymentReference, $notes, $fingerprint, $intakeId): OfflineAdmissionReceipt {
            EventWriteGuard::findOrFail($eventId, lockForUpdate: true);
            $this->catalog->authorizeManageAdmissions($actor, $eventId);

            $existing = Order::query()->forOwner(includeGlobal: false)
                ->where('intake_source', 'offline_event_admission')
                ->where('intake_id', $intakeId)
                ->first();

            if ($existing !== null) {
                $existing = $this->lockOrder((string) $existing->getKey());
                $offline = $this->offlineMetadata($existing, $eventId);

                if (($offline['request_fingerprint'] ?? null) !== $fingerprint) {
                    throw new InvalidArgumentException('This admission request ID was already used with different inputs.');
                }

                $registration = $this->registration($eventId, (string) $existing->getKey());

                return $this->receipt($existing, $registration->id, $this->registrationsApi->passIdsForRegistration($registration->id));
            }

            $ticketTypeClass = ModelClassGuard::assertModelClass($this->ticketTypes->ticketTypeModelClass());
            $ticket = $ticketTypeClass::query()->with('ticketable')->whereKey($ticketTypeId)->lockForUpdate()->firstOrFail();
            $scope = EventTicketScope::ids($ticket);
            $ticketStatus = $ticket->getAttribute('status');
            $ticketStatusValue = $ticketStatus instanceof TicketTypeStatus ? $ticketStatus->value : (string) $ticketStatus;

            if ($scope['event_id'] !== $eventId || $ticketStatusValue !== TicketTypeStatus::Active->value) {
                throw new InvalidArgumentException('The selected ticket does not belong to this event or is not active.');
            }

            $scopeType = $scope['event_session_id'] !== null ? 'session' : ($scope['event_occurrence_id'] !== null ? 'occurrence' : 'event');
            $scopeId = $scope['event_session_id'] ?? $scope['event_occurrence_id'] ?? $eventId;
            $basePrice = max(0, (int) ($ticket->getAttribute('price') ?? 0));

            if ($basePrice === 0 && $paymentState === OfflineAdmissionPaymentState::Pending) {
                throw new InvalidArgumentException('A free admission does not need a pending payment.');
            }

            if ($basePrice === 0 && $method !== OfflineAdmissionPaymentMethod::Complimentary) {
                throw new InvalidArgumentException('Free admissions must use the complimentary payment method.');
            }

            $discount = $method === OfflineAdmissionPaymentMethod::Complimentary ? $basePrice : 0;
            $amount = $basePrice - $discount;
            $currency = mb_strtoupper((string) ($ticket->getAttribute('currency') ?: config('events.defaults.currency', 'MYR')));
            $reference = $this->normalizeReference($paymentReference);
            $offline = [
                'event_id' => $eventId,
                'ticket_type_id' => $ticketTypeId,
                'request_fingerprint' => $fingerprint,
                'recorded_by_type' => $actor->getMorphClass(),
                'recorded_by_id' => (string) $actor->getKey(),
                'payment_method' => $method->value,
                'payment_state' => $paymentState->value,
                'payment_reference' => $reference,
            ];

            $intake = $this->orders->createOrder(
                orderData: [
                    'customer_id' => (string) $actor->getKey(),
                    'customer_type' => $actor->getMorphClass(),
                    'subtotal' => $basePrice,
                    'discount_total' => $discount,
                    'shipping_total' => 0,
                    'tax_total' => 0,
                    'grand_total' => $amount,
                    'currency' => $currency,
                    'notes' => $notes,
                    'metadata' => [
                        'event_id' => $eventId,
                        'event_fulfillment' => 'event_registration',
                        'offline_admission' => $offline,
                    ],
                ],
                items: [[
                    'purchasable_id' => $ticketTypeId,
                    'purchasable_type' => $ticket->getMorphClass(),
                    'name' => $ticket->getAttribute('name'),
                    'sku' => $ticket->getAttribute('code'),
                    'quantity' => 1,
                    'unit_price' => $basePrice,
                    'discount_amount' => $discount,
                    'tax_amount' => 0,
                    'currency' => $currency,
                    'options' => [
                        'event_fulfillment' => 'event_registration',
                        ...$scope,
                        'participants' => [$participant],
                    ],
                    'metadata' => ['offline_admission' => $offline],
                ]],
                intakeSource: 'offline_event_admission',
                intakeId: $intakeId,
            );

            $order = $this->lockOrder($intake->id);

            if (($this->offlineMetadata($order, $eventId)['request_fingerprint'] ?? null) !== $fingerprint) {
                throw new InvalidArgumentException('This admission request ID was already used with different inputs.');
            }

            $item = $order->items()->sole();
            $ids = $this->registrations->handle(
                scopeType: $scopeType,
                scopeId: $scopeId,
                orderItemId: (string) $item->getKey(),
                participants: [$participant],
                purchaser: $actor,
                options: [
                    'registration_status' => 'pending',
                    'item_status' => 'pending',
                    'source' => 'offline_admission',
                    'payment_status' => 'pending',
                    'metadata' => ['offline_admission' => $offline],
                    'notes' => $notes,
                ],
            );

            $registrationId = $ids[0] ?? throw new InvalidArgumentException('The offline admission registration could not be created.');
            $this->recorder?->record(new OfflineAdmissionRecordedData(
                registrationId: $registrationId,
                eventId: $eventId,
                actorType: $actor->getMorphClass(),
                actorId: (string) $actor->getKey(),
                participantType: $participant['participant_type'] ?? null,
                participantId: $participant['participant_id'] ?? null,
            ));

            if ($paymentState === OfflineAdmissionPaymentState::Confirmed) {
                if ($amount === 0) {
                    $this->fulfillment->confirmFree($intake->id);
                } else {
                    $this->payments->confirm($intake->id, $reference, $method->gateway(), $amount, [
                        'offline_admission' => $offline,
                        'recorded_by_type' => $actor->getMorphClass(),
                        'recorded_by_id' => (string) $actor->getKey(),
                    ]);
                }
            }

            return $this->receipt($order, $registrationId, []);
        });

        return $paymentState === OfflineAdmissionPaymentState::Confirmed ? $this->settle($eventId, $receipt->orderId) : $receipt;
    }

    public function confirm(
        string $eventId,
        string $orderId,
        Authenticatable $actor,
        OfflineAdmissionPaymentMethod $method,
        ?string $paymentReference = null,
        ?string $notes = null,
    ): OfflineAdmissionReceipt {
        if (! $actor instanceof Model) {
            throw new InvalidArgumentException('A persisted admission actor is required.');
        }

        $this->authorize($eventId, $actor);
        $this->assertUuid($orderId);

        if ($method === OfflineAdmissionPaymentMethod::Complimentary) {
            throw new InvalidArgumentException('Choose cash or bank transfer when confirming a pending admission.');
        }

        $this->connection()->transaction(function () use ($eventId, $orderId, $actor, $method, $paymentReference, $notes): void {
            EventWriteGuard::findOrFail($eventId, lockForUpdate: true);
            $order = $this->lockOrder($orderId);
            $this->catalog->authorizeManageAdmissions($actor, $eventId);
            $offline = $this->offlineMetadata($order, $eventId);
            $registration = $this->registration($eventId, $orderId);
            $this->registrationsApi->lock($registration->id);

            if ($order->isPaid()) {
                if (($offline['payment_state'] ?? null) !== 'confirmed') {
                    throw new InvalidArgumentException('The offline payment has not been confirmed.');
                }

                return;
            }

            if (($offline['payment_state'] ?? null) !== 'pending' || ! $order->status instanceof PendingPayment) {
                throw new InvalidArgumentException('Only pending offline admissions can be confirmed.');
            }

            $item = $order->items()->with('purchasable')->sole();
            $ticket = $item->purchasable;

            if (! $ticket instanceof Model) {
                throw new InvalidArgumentException('The pending order does not reference a valid ticket.');
            }

            $ticketTypeClass = ModelClassGuard::assertModelClass($this->ticketTypes->ticketTypeModelClass());
            $ticket = $ticketTypeClass::query()->with('ticketable')->whereKey($ticket->getKey())->lockForUpdate()->firstOrFail();
            $ticketStatus = $ticket->getAttribute('status');
            $ticketStatusValue = $ticketStatus instanceof TicketTypeStatus ? $ticketStatus->value : (string) $ticketStatus;

            if ((string) $ticket->getKey() !== ($offline['ticket_type_id'] ?? null) || EventTicketScope::ids($ticket)['event_id'] !== $eventId || $ticketStatusValue !== TicketTypeStatus::Active->value) {
                throw new InvalidArgumentException('The pending order ticket does not belong to this event or is no longer active.');
            }

            $storedReference = $offline['payment_reference'] ?? null;
            $reference = $this->normalizeReference(filled($paymentReference) ? $paymentReference : (is_string($storedReference) ? $storedReference : null));
            $confirmed = array_replace($offline, [
                'payment_method' => $method->value,
                'payment_state' => 'confirmed',
                'payment_reference' => $reference,
                'confirmed_by_type' => $actor->getMorphClass(),
                'confirmed_by_id' => (string) $actor->getKey(),
            ]);

            $this->metadata->merge($orderId, ['offline_admission' => $confirmed]);

            if ($notes !== null && mb_trim($notes) !== '') {
                $this->administration->updateNotes($orderId, ['notes' => mb_trim($notes)]);
            }

            $this->payments->confirm($orderId, $reference, $method->gateway(), (int) $order->grand_total, ['offline_admission' => $confirmed]);
        });

        return $this->settle($eventId, $orderId);
    }

    private function settle(string $eventId, string $orderId): OfflineAdmissionReceipt
    {
        return $this->connection()->transaction(function () use ($eventId, $orderId): OfflineAdmissionReceipt {
            EventWriteGuard::findOrFail($eventId, lockForUpdate: true);
            $order = $this->lockOrder($orderId);
            $offline = $this->offlineMetadata($order, $eventId);

            $complimentary = (int) $order->grand_total === 0
                && ($offline['payment_method'] ?? null) === OfflineAdmissionPaymentMethod::Complimentary->value
                && ($order->status instanceof Processing || $order->status instanceof Completed);

            if ((! $order->isPaid() && ! $complimentary) || ($offline['payment_state'] ?? null) !== 'confirmed') {
                throw new InvalidArgumentException('The offline payment has not been confirmed.');
            }

            $registration = $this->registration($eventId, $orderId);
            $this->registrationsApi->lock($registration->id);
            $registration = $this->registration($eventId, $orderId);

            if (in_array($registration->status, ['checked_in', 'completed', 'no_show'], true) && $registration->paymentStatus === 'paid') {
                return $this->receipt($order, $registration->id, $this->registrationsApi->passIdsForRegistration($registration->id));
            }

            if (! in_array($registration->status, ['pending', 'confirmed'], true)) {
                throw new InvalidArgumentException('This admission registration cannot be settled in its current state.');
            }

            if ($registration->paymentStatus !== 'paid' || $registration->status === 'pending') {
                if ($this->sync->handle($orderId, Order::class, 'paid', [$registration->id]) !== 1) {
                    throw new InvalidArgumentException('The paid offline admission registration was not synchronized.');
                }
            }

            return $this->receipt($order, $registration->id, $this->issuePasses->handle($registration->id));
        });
    }

    private function lockOrder(string $orderId): Order
    {
        $order = Order::query()->forOwner(includeGlobal: false)->whereKey($orderId)->lockForUpdate()->firstOrFail();

        if ($order->status instanceof Canceled || $order->status instanceof Fraud || $order->status instanceof Refunded || $order->status instanceof Returned) {
            throw new InvalidArgumentException('A terminal offline admission cannot be confirmed.');
        }

        return $order;
    }

    /** @return array<string, mixed> */
    private function offlineMetadata(Order $order, string $eventId): array
    {
        $metadata = $order->metadata ?? [];
        $offline = $metadata['offline_admission'] ?? null;

        if (($metadata['event_id'] ?? null) !== $eventId || ! is_array($offline) || ($offline['event_id'] ?? null) !== $eventId) {
            throw new InvalidArgumentException('The selected order is not an offline admission for this event.');
        }

        return $offline;
    }

    private function registration(string $eventId, string $orderId): RegistrationSummary
    {
        return $this->registrationsApi->offlineAdmissionForOrder($eventId, $orderId, Order::class)
            ?? throw new InvalidArgumentException('The offline admission must have exactly one root event registration.');
    }

    private function authorize(string $eventId, Model & Authenticatable $actor): void
    {
        if (! $actor->exists) {
            throw new InvalidArgumentException('A persisted admission actor is required.');
        }

        $this->assertUuid($eventId);
        $this->assertUuid((string) $actor->getKey());
        EventWriteGuard::findOrFail($eventId);
        $this->catalog->authorizeManageAdmissions($actor, $eventId);
    }

    /** @param array<string, mixed> $participant */
    private function requestFingerprint(
        string $eventId,
        string $ticketTypeId,
        array $participant,
        Model $actor,
        OfflineAdmissionPaymentState $paymentState,
        OfflineAdmissionPaymentMethod $method,
        ?string $reference,
        ?string $notes,
        ?string $evidenceFingerprint,
    ): string {
        if ($evidenceFingerprint !== null) {
            unset($participant['metadata']);
        }

        $payload = $this->canonicalize([
            'event' => $eventId,
            'ticket' => $ticketTypeId,
            'participant' => $participant,
            'actor_type' => $actor->getMorphClass(),
            'actor_id' => (string) $actor->getKey(),
            'payment_state' => $paymentState->value,
            'payment_method' => $method->value,
            'reference' => mb_trim((string) $reference),
            'notes' => mb_trim((string) $notes),
            'evidence' => $evidenceFingerprint,
        ]);

        return hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function canonicalize(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }

        return $value;
    }

    private function assertUuid(string $id): void
    {
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('Invalid offline admission identifier.');
        }
    }

    private function connection(): Connection
    {
        $connection = DB::connection();

        foreach ([ModelResolver::eventClass(), ModelResolver::occurrenceClass(), ModelResolver::sessionClass(), ModelResolver::registrationClass(), ModelClassGuard::assertModelClass($this->ticketTypes->ticketTypeModelClass()), Order::class, OrderItem::class, OrderPayment::class] as $class) {
            if ((new $class)->getConnection() !== $connection) {
                throw new LogicException('Offline admission requires a shared database connection.');
            }
        }

        return $connection;
    }

    /** @param list<string> $passes */
    private function receipt(Order $order, string $registrationId, array $passes): OfflineAdmissionReceipt
    {
        return new OfflineAdmissionReceipt((string) $order->getKey(), $registrationId, $passes, (int) $order->grand_total, (string) $order->currency);
    }

    private function normalizeReference(?string $reference): string
    {
        $reference = mb_trim((string) $reference);

        return $reference !== '' ? mb_substr($reference, 0, 120) : 'offline-' . str()->uuid();
    }
}
