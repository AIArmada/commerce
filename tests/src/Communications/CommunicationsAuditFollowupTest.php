<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Communications\Contracts\DeliveryFencing;
use AIArmada\Communications\Data\ProviderEventData;
use AIArmada\Communications\Enums\CommunicationCategory;
use AIArmada\Communications\Enums\CommunicationDirection;
use AIArmada\Communications\Enums\CommunicationPriority;
use AIArmada\Communications\Enums\CommunicationStatus;
use AIArmada\Communications\Enums\DeliveryStatus;
use AIArmada\Communications\Events\CommunicationCancelled;
use AIArmada\Communications\Features\Aggregate\Api\CommunicationCancellation;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationRecipient;
use AIArmada\Communications\Features\Delivery\Actions\ApplyProviderEventAction;
use AIArmada\Communications\Features\Delivery\Actions\CancelCommunicationDeliveryAction;
use AIArmada\Communications\Features\Delivery\Actions\RetryCommunicationDeliveryAction;
use AIArmada\Communications\Features\Delivery\Api\WebhookReplay;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Features\Delivery\Models\CommunicationEvent;
use AIArmada\Communications\Features\RecipientRouting\Actions\SaveRecipientPreference;
use AIArmada\Communications\Integrations\Activitylog\ActivitylogCommunicationAuditRecorder;
use AIArmada\Communications\Models\Communication;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Spatie\Activitylog\Support\ActivityLogger;
use Spatie\Activitylog\Support\PendingActivityLog;

function commAuditCommunication(array $attributes = []): Communication
{
    $communication = (new Communication)->forceFill(array_merge([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'communications-audit-followup',
        'status' => CommunicationStatus::Queued,
    ], $attributes));
    $communication->save();

    return $communication;
}

function commAuditDelivery(Communication $communication, array $attributes = []): CommunicationDelivery
{
    $recipient = CommunicationRecipient::create([
        'communication_id' => $communication->id,
        'role' => 'to',
    ]);

    $delivery = (new CommunicationDelivery)->forceFill(array_merge([
        'communication_id' => $communication->id,
        'recipient_id' => $recipient->id,
        'channel' => 'mail',
        'provider' => 'smtp',
        'status' => DeliveryStatus::Pending,
        'attempt_count' => 0,
        'max_attempts' => 3,
    ], $attributes));
    $delivery->save();

    return $delivery;
}

test('retries a failed delivery into a fenced sending attempt that can complete externally', function (): void {
    $communication = commAuditCommunication(['status' => CommunicationStatus::PartiallyCompleted]);
    $delivery = commAuditDelivery($communication, [
        'status' => DeliveryStatus::Failed,
        'failed_at' => CarbonImmutable::now(),
    ]);

    $attempt = app(RetryCommunicationDeliveryAction::class)->handle($delivery->id);

    expect($delivery->fresh()->status)->toBe(DeliveryStatus::Sending)
        ->and($attempt->attempt_number)->toBe(1)
        ->and($attempt->metadata['delivery_fence'] ?? null)->toBeArray()
        ->and($attempt->metadata['delivery_fence']['delivery_id'] ?? null)->toBe($delivery->id);

    $recorded = app(DeliveryFencing::class)->recordExternalSent(
        $communication->id,
        $delivery->id,
        $attempt->id,
        ['provider_message_id' => 'msg-retry-completed'],
    );

    expect($recorded)->toBeTrue()
        ->and($delivery->fresh()->status)->toBe(DeliveryStatus::Sent);
});

test('recalculates aggregate status after provider events, replays, and delivery cancellation', function (): void {
    $providerCommunication = commAuditCommunication();
    $providerDelivery = commAuditDelivery($providerCommunication);

    app(ApplyProviderEventAction::class)->handle(new ProviderEventData(
        provider: 'test',
        providerEventId: 'audit-provider-recalc-' . uniqid(),
        providerMessageId: null,
        eventType: 'delivery',
        occurredAt: CarbonImmutable::now(),
        communicationId: $providerCommunication->id,
        deliveryId: $providerDelivery->id,
    ));

    expect($providerDelivery->fresh()->status)->toBe(DeliveryStatus::Delivered)
        ->and($providerCommunication->fresh()->status)->toBe(CommunicationStatus::Completed);

    $replayCommunication = commAuditCommunication();
    $replayDelivery = commAuditDelivery($replayCommunication);
    $event = (new CommunicationEvent)->forceFill([
        'communication_id' => $replayCommunication->id,
        'delivery_id' => $replayDelivery->id,
        'event' => 'delivery',
        'source' => 'provider',
        'provider' => 'test-replay',
        'provider_event_id' => 'audit-replay-' . uniqid(),
        'occurred_at' => CarbonImmutable::now(),
        'received_at' => CarbonImmutable::now(),
        'payload' => [],
    ]);
    $event->save();

    expect(app(WebhookReplay::class)->replay($event->id, true))->toBe('replayed')
        ->and($replayDelivery->fresh()->status)->toBe(DeliveryStatus::Delivered)
        ->and($replayCommunication->fresh()->status)->toBe(CommunicationStatus::Completed);

    $cancelCommunication = commAuditCommunication();
    $cancelDelivery = commAuditDelivery($cancelCommunication);

    app(CancelCommunicationDeliveryAction::class)->handle($cancelDelivery->id);

    expect($cancelDelivery->fresh()->status)->toBe(DeliveryStatus::Cancelled)
        ->and($cancelCommunication->fresh()->status)->toBe(CommunicationStatus::Cancelled)
        ->and($cancelCommunication->fresh()->cancelled_at)->not->toBeNull();
});

test('rejects duplicate recipient preference keys on create and update', function (): void {
    $recipient = User::factory()->create();
    $action = app(SaveRecipientPreference::class);

    OwnerContext::withOwner(null, function () use ($recipient, $action): void {
        $first = $action->create($recipient, ['category' => 'marketing']);
        expect($first->exists)->toBeTrue()
            ->and(fn () => $action->create($recipient, ['category' => 'marketing']))
            ->toThrow(RuntimeException::class, 'Duplicate recipient preference key.');

        $mail = $action->create($recipient, ['channel' => 'mail', 'category' => 'promo']);
        $sms = $action->create($recipient, ['channel' => 'sms', 'category' => 'promo']);

        expect(fn () => $action->update($recipient, $sms, ['channel' => 'mail']))
            ->toThrow(RuntimeException::class, 'Duplicate recipient preference key.')
            ->and($sms->fresh()->channel)->toBe('sms')
            ->and($mail->fresh()->channel)->toBe('mail');
    });
});

test('records actor identity and resolves model causers in activitylog audit entries', function (): void {
    $actor = User::factory()->create();
    $properties = null;
    $causer = null;

    $logger = Mockery::mock(ActivityLogger::class);
    $logger->shouldReceive('withProperties')
        ->once()
        ->withArgs(function (array $candidate) use (&$properties): bool {
            $properties = $candidate;

            return true;
        })
        ->andReturnSelf();
    $logger->shouldReceive('event')->once()->with('communication.manual_retry')->andReturnSelf();
    $logger->shouldReceive('causedBy')
        ->once()
        ->withArgs(function (mixed $candidate) use (&$causer): bool {
            $causer = $candidate;

            return true;
        })
        ->andReturnSelf();
    $logger->shouldReceive('log')->once()->with('Communication manually retried');

    $pending = Mockery::mock(PendingActivityLog::class);
    $pending->shouldReceive('useLog')->once()->with('communications');
    $pending->shouldReceive('logger')->once()->andReturn($logger);
    app()->instance(PendingActivityLog::class, $pending);

    (new ActivitylogCommunicationAuditRecorder)->recordManualRetry(
        'communication-id',
        User::class,
        (string) $actor->getKey(),
        'manual retry',
    );

    expect($properties)->toBeArray()
        ->and($properties['action'])->toBe('manual_retry')
        ->and($properties['actor_type'])->toBe(User::class)
        ->and($properties['actor_id'])->toBe((string) $actor->getKey())
        ->and($causer)->toBeInstanceOf(User::class)
        ->and($causer->getKey())->toBe($actor->getKey());
});

test('cancellation restoration stamps cancelled_at and prevents duplicate cancellation events', function (): void {
    Event::fake([CommunicationCancelled::class]);

    $communication = commAuditCommunication([
        'status' => CommunicationStatus::Cancelled,
        'cancelled_at' => null,
    ]);
    $cancellation = app(CommunicationCancellation::class);

    DB::transaction(function () use ($communication, $cancellation): void {
        $locked = Communication::query()->whereKey($communication->id)->lockForUpdate()->firstOrFail();
        $cancellation->restoreCancelledStatus($locked);
    });

    expect($communication->fresh()->cancelled_at)->not->toBeNull();

    $cancellation->cancel($communication->id);

    Event::assertNotDispatched(CommunicationCancelled::class);
    expect($communication->fresh()->status)->toBe(CommunicationStatus::Cancelled);
});
