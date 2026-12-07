<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\CanonicalJson;
use AIArmada\Communications\Contracts\CommunicationRecorder;
use AIArmada\Communications\Data\CommunicationContextData;
use AIArmada\Communications\Data\PlannedDeliveryData;
use AIArmada\Communications\Data\ProviderEventData;
use AIArmada\Communications\Data\RenderedContentData;
use AIArmada\Communications\Enums\CommunicationCategory;
use AIArmada\Communications\Enums\CommunicationDirection;
use AIArmada\Communications\Enums\CommunicationPriority;
use AIArmada\Communications\Enums\CommunicationStatus;
use AIArmada\Communications\Enums\DeliveryStatus;
use AIArmada\Communications\Enums\RecipientRole;
use AIArmada\Communications\Enums\SuppressionReason;
use AIArmada\Communications\Enums\TemplateStatus;
use AIArmada\Communications\Events\CommunicationCancelled;
use AIArmada\Communications\Events\CommunicationCreated;
use AIArmada\Communications\Features\Aggregate\Actions\AddCommunicationRecipientAction;
use AIArmada\Communications\Features\Aggregate\Actions\CancelCommunicationAction;
use AIArmada\Communications\Features\Aggregate\Actions\CreateCommunicationAction;
use AIArmada\Communications\Features\Aggregate\Actions\RedactCommunicationPayloadAction;
use AIArmada\Communications\Features\Aggregate\Actions\RenderCommunicationContentAction;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationContent;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationRecipient;
use AIArmada\Communications\Features\Delivery\Actions\ApplyProviderEventAction;
use AIArmada\Communications\Features\Delivery\Actions\CompleteDeliveryAttemptAction;
use AIArmada\Communications\Features\Delivery\Actions\ManagedNotificationLifecycle;
use AIArmada\Communications\Features\Delivery\Actions\PlanCommunicationDeliveriesAction;
use AIArmada\Communications\Features\Delivery\Actions\RecordNotificationSendingAction;
use AIArmada\Communications\Features\Delivery\Actions\RecordProviderEventAction;
use AIArmada\Communications\Features\Delivery\Actions\StartDeliveryAttemptAction;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Features\Delivery\Models\CommunicationEvent;
use AIArmada\Communications\Features\Suppressions\Actions\CreateSuppressionAction;
use AIArmada\Communications\Features\Suppressions\Actions\LiftSuppressionAction;
use AIArmada\Communications\Features\Templates\Models\CommunicationTemplate;
use AIArmada\Communications\Models\Communication;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Event;

test('CreateCommunicationAction creates communication and dispatches event', function (): void {
    Event::fake([CommunicationCreated::class]);

    $action = app(CreateCommunicationAction::class);

    $context = CommunicationContextData::from([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::High,
        'purpose' => 'test-action',
    ]);

    $communication = Communication::query()->findOrFail($action->handle($context));

    expect($communication)->toBeInstanceOf(Communication::class);
    expect($communication->purpose)->toBe('test-action');
    expect($communication->status->value)->toBe('draft');

    Event::assertDispatched(CommunicationCreated::class);
});

test('AddCommunicationRecipientAction adds recipient to communication', function (): void {
    $communication = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'recipient-test',
        'status' => CommunicationStatus::Draft,
    ]);
    $communication->save();

    $action = app(AddCommunicationRecipientAction::class);
    $recipient = $action->handle(
        communicationId: $communication->id,
        recipientType: 'user',
        recipientId: 'user-123',
        role: RecipientRole::To,
        snapshot: ['display_name' => 'John Doe', 'external_key' => 'user-123'],
    );

    expect($recipient->communication_id)->toBe($communication->id);
    expect($recipient->role->value)->toBe('to');
    expect($recipient->recipient_type)->toBe('user');
    expect($recipient->recipient_id)->toBe('user-123');
});

test('CreateSuppressionAction creates suppression', function (): void {
    $action = app(CreateSuppressionAction::class);
    $suppression = $action->handle(
        destinationHash: hash('sha256', 'spam@example.com'),
        channel: 'mail',
        reason: SuppressionReason::Complained,
        metadata: ['source' => 'feedback-loop'],
    );

    expect($suppression->channel)->toBe('mail');
    expect($suppression->reason->value)->toBe('complained');
    expect($suppression->starts_at)->not->toBeNull();
});

test('LiftSuppressionAction lifts a suppression', function (): void {
    $action = app(CreateSuppressionAction::class);
    $suppression = $action->handle(
        destinationHash: hash('sha256', 'bounced@example.com'),
        channel: 'mail',
        reason: SuppressionReason::Bounced,
    );

    $liftAction = app(LiftSuppressionAction::class);
    $result = $liftAction->handle($suppression->id);

    expect($result->id)->toBe($suppression->id);
    expect($result->lifted_at)->not->toBeNull();
});

test('RedactCommunicationPayloadAction redacts content payload', function (): void {
    $communication = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'redact-test',
        'status' => CommunicationStatus::Draft,
    ]);
    $communication->save();

    $content = CommunicationContent::create([
        'communication_id' => $communication->id,
        'channel' => 'mail',
        'subject' => 'Test',
        'content_text' => 'Body',
        'checksum' => md5('Body'),
        'rendered_at' => CarbonImmutable::now(),
        'payload' => ['password' => 'secret123', 'email' => 'test@example.com'],
    ]);

    $action = app(RedactCommunicationPayloadAction::class);
    $action->handleContent($content->id);

    $fresh = CommunicationContent::find($content->id);
    expect($fresh->payload['password'])->toBe('**[REDACTED]**');
    expect($fresh->payload['email'])->toBe('test@example.com');
});

test('delivery attempt payloads are redacted before persistence', function (): void {
    $communication = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'attempt-redaction-test',
        'status' => CommunicationStatus::Draft,
    ]);
    $communication->save();

    $recipient = CommunicationRecipient::create([
        'communication_id' => $communication->id,
        'role' => RecipientRole::To,
    ]);

    $delivery = (new CommunicationDelivery)->forceFill([
        'communication_id' => $communication->id,
        'recipient_id' => $recipient->id,
        'channel' => 'mail',
        'provider' => 'array',
        'status' => DeliveryStatus::Pending,
        'attempt_count' => 0,
        'max_attempts' => 3,
    ]);
    $delivery->save();

    $attempt = app(StartDeliveryAttemptAction::class)->handle(
        deliveryId: $delivery->id,
        requestPayload: ['token' => 'request-secret', 'message' => 'safe'],
    );

    $attempt = app(CompleteDeliveryAttemptAction::class)->handle(
        attemptId: $attempt->id,
        responsePayload: ['authorization' => 'response-secret', 'status' => 'ok'],
    );

    expect(CanonicalJson::normalize($attempt->fresh()->request_payload))->toBe(CanonicalJson::normalize([
        'token' => '**[REDACTED]**',
        'message' => 'safe',
    ]))->and(CanonicalJson::normalize($attempt->fresh()->response_payload))->toBe(CanonicalJson::normalize([
        'authorization' => '**[REDACTED]**',
        'status' => 'ok',
    ]));
});

test('RecordDeliveryOutcome marks sending and sent', function (): void {
    $recorder = app(CommunicationRecorder::class);
    $communication = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'recorder-test',
        'status' => CommunicationStatus::Draft,
    ]);
    $communication->save();

    $recipient = CommunicationRecipient::create([
        'communication_id' => $communication->id,
        'role' => 'to',
    ]);

    $delivery = (new CommunicationDelivery)->forceFill([
        'communication_id' => $communication->id,
        'recipient_id' => $recipient->id,
        'channel' => 'mail',
        'provider' => 'array',
        'status' => DeliveryStatus::Pending,
        'attempt_count' => 0,
        'max_attempts' => 3,
    ]);
    $delivery->save();

    $recorder->markSending($communication->id, $delivery->id);
    expect($delivery->fresh()->status->value)->toBe('sending');

    $recorder->markSent($communication->id, $delivery->id, ['provider_message_id' => 'msg_123']);
    $freshDelivery = $delivery->fresh();
    expect($freshDelivery->status->value)->toBe('sent');
    expect($freshDelivery->provider_message_id)->toBe('msg_123');
});

test('RecordDeliveryOutcome records failure', function (): void {
    $recorder = app(CommunicationRecorder::class);
    $communication = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'failure-test',
        'status' => CommunicationStatus::Draft,
    ]);
    $communication->save();

    $recipient = CommunicationRecipient::create([
        'communication_id' => $communication->id,
        'role' => 'to',
    ]);

    $delivery = (new CommunicationDelivery)->forceFill([
        'communication_id' => $communication->id,
        'recipient_id' => $recipient->id,
        'channel' => 'mail',
        'provider' => 'array',
        'status' => DeliveryStatus::Pending,
        'attempt_count' => 0,
        'max_attempts' => 3,
    ]);
    $delivery->save();

    $recorder->markFailed($communication->id, $delivery->id, 'Connection timeout');
    $freshDelivery = $delivery->fresh();
    expect($freshDelivery->status->value)->toBe('failed');
    expect($freshDelivery->failure_message)->toBe('Connection timeout');
});

test('notification delivery transitions reject mismatched communication ids', function (): void {
    $communication = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'delivery-owner',
        'status' => CommunicationStatus::Draft,
    ]);
    $communication->save();
    $otherCommunication = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'other-delivery-owner',
        'status' => CommunicationStatus::Draft,
    ]);
    $otherCommunication->save();
    $recipient = CommunicationRecipient::create([
        'communication_id' => $communication->id,
        'role' => 'to',
    ]);
    $delivery = (new CommunicationDelivery)->forceFill([
        'communication_id' => $communication->id,
        'recipient_id' => $recipient->id,
        'channel' => 'mail',
        'provider' => 'array',
        'status' => DeliveryStatus::Pending,
        'attempt_count' => 0,
        'max_attempts' => 3,
    ]);
    $delivery->save();

    expect(fn () => app(RecordNotificationSendingAction::class)->handle(
        $otherCommunication->id,
        $delivery->id,
    ))->toThrow(RuntimeException::class, 'Delivery does not belong to the supplied communication.');

    expect($delivery->fresh()->status)->toBe(DeliveryStatus::Pending);
});

test('planned deliveries require recipients and content from the same communication', function (): void {
    $communication = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'planned-delivery-owner',
        'status' => CommunicationStatus::Draft,
    ]);
    $communication->save();
    $otherCommunication = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'planned-delivery-other',
        'status' => CommunicationStatus::Draft,
    ]);
    $otherCommunication->save();
    $otherRecipient = CommunicationRecipient::create([
        'communication_id' => $otherCommunication->id,
        'role' => 'to',
    ]);

    $plan = new PlannedDeliveryData(
        recipientId: $otherRecipient->id,
        channel: 'mail',
        destinationHash: hash('sha256', 'recipient@example.com'),
        destinationHint: 'r***@example.com',
        destinationCiphertext: 'encrypted',
    );

    expect(fn () => app(PlanCommunicationDeliveriesAction::class)->handle(
        $communication->id,
        [$plan],
    ))->toThrow(ModelNotFoundException::class);

    expect(CommunicationDelivery::query()
        ->where('communication_id', $communication->id)
        ->count())->toBe(0);
});

test('provider events derive and validate their communication links', function (): void {
    $communication = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'provider-link-owner',
        'status' => CommunicationStatus::Draft,
    ]);
    $communication->save();
    $recipient = CommunicationRecipient::create([
        'communication_id' => $communication->id,
        'role' => 'to',
    ]);
    $delivery = (new CommunicationDelivery)->forceFill([
        'communication_id' => $communication->id,
        'recipient_id' => $recipient->id,
        'channel' => 'mail',
        'provider' => 'array',
        'status' => DeliveryStatus::Pending,
        'attempt_count' => 0,
        'max_attempts' => 3,
    ]);
    $delivery->save();

    $event = app(RecordProviderEventAction::class)->handle(
        provider: 'test',
        providerEventId: 'provider-derived-communication',
        event: 'delivery',
        deliveryId: $delivery->id,
    );

    expect($event->communication_id)->toBe($communication->id)
        ->and($event->delivery_id)->toBe($delivery->id);

    CommunicationEvent::saving(static fn (): bool => false);

    expect(fn () => app(RecordProviderEventAction::class)->handle(
        provider: 'test',
        providerEventId: 'provider-vetoed',
        event: 'delivery',
        deliveryId: $delivery->id,
    ))->toThrow(RuntimeException::class, 'Provider event persistence was cancelled.')
        ->and(CommunicationEvent::query()->where('provider_event_id', 'provider-vetoed')->exists())->toBeFalse();
});

test('CancelCommunicationAction cancels communication once and preserves the original timestamp on replay', function (): void {
    Event::fake([CommunicationCancelled::class]);

    $communication = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'cancel-test',
        'status' => CommunicationStatus::Draft,
    ]);
    $communication->save();

    app(CancelCommunicationAction::class)->handle($communication->id);
    $fresh = $communication->fresh();

    expect($fresh->status->value)->toBe('cancelled')
        ->and($fresh->cancelled_at)->not->toBeNull();

    app(CancelCommunicationAction::class)->handle($communication->id, 'Replay');

    expect($communication->refresh()->cancelled_at?->toIso8601String())->toBe($fresh->cancelled_at?->toIso8601String());
    Event::assertDispatchedTimes(CommunicationCancelled::class, 1);
});

test('RenderCommunicationContentAction works with null renderer', function (): void {
    $action = app(RenderCommunicationContentAction::class);
    $template = (new CommunicationTemplate)->forceFill([
        'key' => 'test-template',
        'name' => 'Test Template',
        'category' => 'mail',
        'status' => TemplateStatus::Draft,
    ]);
    $template->save();

    $content = $action->handle($template->id, 'mail', 'en', []);

    expect($content)->toBeInstanceOf(RenderedContentData::class);
    expect($content->channel)->toBe('mail');
});

test('ApplyProviderEventAction allows events without provider ids', function (): void {
    $action = app(ApplyProviderEventAction::class);

    $communicationOne = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'provider-event-one',
        'status' => CommunicationStatus::Draft,
    ]);
    $communicationOne->save();

    $recipientOne = CommunicationRecipient::create([
        'communication_id' => $communicationOne->id,
        'role' => 'to',
    ]);

    $deliveryOne = (new CommunicationDelivery)->forceFill([
        'communication_id' => $communicationOne->id,
        'recipient_id' => $recipientOne->id,
        'channel' => 'mail',
        'provider' => 'array',
        'status' => DeliveryStatus::Pending,
        'attempt_count' => 0,
        'max_attempts' => 3,
    ]);
    $deliveryOne->save();

    $communicationTwo = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'provider-event-two',
        'status' => CommunicationStatus::Draft,
    ]);
    $communicationTwo->save();

    $recipientTwo = CommunicationRecipient::create([
        'communication_id' => $communicationTwo->id,
        'role' => 'to',
    ]);

    $deliveryTwo = (new CommunicationDelivery)->forceFill([
        'communication_id' => $communicationTwo->id,
        'recipient_id' => $recipientTwo->id,
        'channel' => 'mail',
        'provider' => 'array',
        'status' => DeliveryStatus::Pending,
        'attempt_count' => 0,
        'max_attempts' => 3,
    ]);
    $deliveryTwo->save();

    $action->handle(new ProviderEventData(
        provider: 'sendgrid',
        providerEventId: null,
        providerMessageId: null,
        eventType: 'delivery',
        occurredAt: CarbonImmutable::now(),
        communicationId: $communicationOne->id,
        deliveryId: $deliveryOne->id,
        payload: ['delivery_id' => $deliveryOne->id],
    ));

    $action->handle(new ProviderEventData(
        provider: 'sendgrid',
        providerEventId: null,
        providerMessageId: null,
        eventType: 'delivery',
        occurredAt: CarbonImmutable::now(),
        communicationId: $communicationTwo->id,
        deliveryId: $deliveryTwo->id,
        payload: ['delivery_id' => $deliveryTwo->id],
    ));

    expect($deliveryOne->fresh()->status->value)->toBe('delivered');
    expect($deliveryTwo->fresh()->status->value)->toBe('delivered');
});

test('rolls back communication cancellation when the aggregate save is vetoed', function (): void {
    Event::fake([CommunicationCancelled::class]);

    $communication = Communication::query()->findOrFail(app(CreateCommunicationAction::class)->handle(
        CommunicationContextData::from(['purpose' => 'cancel-veto']),
        queued: true,
    ));
    $recipient = CommunicationRecipient::create([
        'communication_id' => $communication->id,
        'role' => 'to',
    ]);
    $delivery = (new CommunicationDelivery)->forceFill([
        'communication_id' => $communication->id,
        'recipient_id' => $recipient->id,
        'channel' => 'mail',
        'provider' => 'array',
        'status' => DeliveryStatus::Queued,
        'attempt_count' => 0,
        'max_attempts' => 3,
    ]);
    $delivery->save();

    Communication::saving(static fn (Communication $candidate): bool => $candidate->status !== CommunicationStatus::Cancelled);

    expect(fn () => app(CancelCommunicationAction::class)->handle($communication->id))->toThrow(RuntimeException::class, 'Communication cancellation persistence was cancelled.')
        ->and($communication->refresh()->status)->toBe(CommunicationStatus::Queued)
        ->and($communication->cancelled_at)->toBeNull()
        ->and($delivery->refresh()->status)->toBe(DeliveryStatus::Queued)
        ->and($delivery->cancelled_at)->toBeNull();
    Event::assertNotDispatched(CommunicationCancelled::class);
});

test('managed cancellation emits no event before the enclosing transaction commits or after rollback', function (): void {
    Event::fake([CommunicationCancelled::class]);
    $communication = Communication::query()->findOrFail(app(CreateCommunicationAction::class)->handle(
        CommunicationContextData::from(['purpose' => 'cancel-outer-rollback']),
        queued: true,
    ));
    $lifecycle = app(ManagedNotificationLifecycle::class);

    expect(fn () => $communication->getConnection()->transaction(function () use ($lifecycle, $communication): void {
        expect($lifecycle->cancelBeforeSend($communication->id, 'Rollback'))->toBeTrue();
        Event::assertNotDispatched(CommunicationCancelled::class);

        throw new RuntimeException('Rollback outer cancellation');
    }))->toThrow(RuntimeException::class, 'Rollback outer cancellation');

    Event::assertNotDispatched(CommunicationCancelled::class);
    expect($communication->refresh()->cancelled_at)->toBeNull();

    expect($lifecycle->cancelBeforeSend($communication->id, 'Commit'))->toBeTrue();
    Event::assertDispatchedTimes(CommunicationCancelled::class, 1);
});
