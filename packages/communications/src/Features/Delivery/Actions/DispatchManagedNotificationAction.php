<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery\Actions;

use AIArmada\Communications\Contracts\CommunicationContextAware;
use AIArmada\Communications\Contracts\CommunicationCreator;
use AIArmada\Communications\Contracts\DestinationResolver;
use AIArmada\Communications\Contracts\NotificationContentCapture;
use AIArmada\Communications\Data\CommunicationContextData;
use AIArmada\Communications\EntryPoints\Jobs\DispatchManagedNotificationJob;
use AIArmada\Communications\Enums\DeliveryStatus;
use AIArmada\Communications\Exceptions\DuplicateCommunicationException;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Models\Communication;
use AIArmada\Communications\Support\EffectiveOwner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Notifications\Notification;
use InvalidArgumentException;
use RuntimeException;

final class DispatchManagedNotificationAction
{
    public function __construct(
        private readonly CommunicationCreator $creator,
        private readonly NotificationContentCapture $contentCapture,
        private readonly DestinationResolver $destinationResolver,
        private readonly ResolveCommunicationEligibilityAction $eligibility,
    ) {}

    public function handle(
        mixed $notifiable,
        Notification $notification,
        CommunicationContextData $context,
    ): Communication {
        return $this->execute(
            $notifiable,
            $notification,
            $context,
            $context->normalizedIdempotencyKey(),
        )['communication'];
    }

    public function handleUnique(
        mixed $notifiable,
        Notification $notification,
        CommunicationContextData $context,
    ): Communication {
        $idempotencyKey = $context->normalizedIdempotencyKey();
        $result = $this->execute($notifiable, $notification, $context, $idempotencyKey);

        if (! $result['created']) {
            throw new DuplicateCommunicationException((string) $idempotencyKey);
        }

        return $result['communication'];
    }

    /**
     * @return array{communication: Communication, created: bool}
     */
    private function execute(
        mixed $notifiable,
        Notification $notification,
        CommunicationContextData $context,
        ?string $idempotencyKey,
    ): array {
        if (! is_object($notifiable) || ! method_exists($notifiable, 'getKey')) {
            throw new InvalidArgumentException('Notifiable must be an object exposing getKey().');
        }

        $notifiableType = $notifiable instanceof Model
            ? $notifiable->getMorphClass()
            : $notifiable::class;

        $effectiveOwner = EffectiveOwner::resolve(Communication::ownerScopeConfig());
        $scheduledAt = $context->scheduledAt !== null ? CarbonImmutable::parse($context->scheduledAt) : null;
        $scheduledForFuture = $scheduledAt !== null && $scheduledAt->greaterThan(CarbonImmutable::now());

        $model = new Communication;
        [$communication, $deliveryIdsByChannel, $created] = $model->getConnection()->transaction(function () use ($model, $notifiable, $notifiableType, $notification, $context, $idempotencyKey, $effectiveOwner, $scheduledAt, $scheduledForFuture): array {
            if ($idempotencyKey !== null) {
                $existing = Communication::query()
                    ->forOwner($effectiveOwner)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing instanceof Communication) {
                    return [$existing, [], false];
                }
            }

            try {
                $communicationId = $this->creator->handle($context, queued: ! $scheduledForFuture);
            } catch (UniqueConstraintViolationException $exception) {
                if ($idempotencyKey === null) {
                    throw $exception;
                }

                $existing = Communication::query()
                    ->forOwner($effectiveOwner)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing instanceof Communication) {
                    return [$existing, [], false];
                }

                throw $exception;
            }

            $communication = $model->newQuery()->forOwner($effectiveOwner)->findOrFail($communicationId);
            $this->contentCapture->recipient($communicationId, $notifiable);

            $channels = method_exists($notification, 'via')
                ? $notification->via($notifiable)
                : ['mail'];

            if (is_string($channels)) {
                $channels = [$channels];
            }

            if (! is_array($channels)) {
                throw new InvalidArgumentException('Notification channels must be a string or an array of strings.');
            }

            $deliveryIdsByChannel = [];

            foreach ($channels as $channel) {
                if (! is_string($channel) || mb_trim($channel) === '') {
                    throw new InvalidArgumentException('Notification channels must be non-empty strings.');
                }

                if (isset($deliveryIdsByChannel[$channel])) {
                    continue;
                }

                $destination = $this->destinationResolver->resolve($notifiable, $channel);
                $destinationHash = $destination?->hash;

                $eligibility = $this->eligibility->handle(
                    recipientType: $notifiableType,
                    recipientId: $notifiable->getKey(),
                    destinationHash: $destinationHash,
                    channel: $channel,
                    category: $context->category,
                );

                if (! $eligibility['eligible']) {
                    continue;
                }

                $content = $this->contentCapture->capture($communicationId, $notifiable, $notification, $channel);

                if ($destination !== null) {
                    $delivery = new CommunicationDelivery;
                    $delivery->communication_id = $communication->id;
                    $delivery->recipient_id = $content->recipientId;
                    $delivery->content_id = $content->contentId;
                    $delivery->channel = $channel;
                    $delivery->provider = $destination->channel;
                    $delivery->destination_ciphertext = $destination->ciphertext;
                    $delivery->destination_hash = $destination->hash;
                    $delivery->destination_hint = $destination->hint;
                    $delivery->status = $scheduledForFuture ? DeliveryStatus::Scheduled : DeliveryStatus::Queued;
                    $delivery->attempt_count = 0;
                    $delivery->max_attempts = (int) config('communications.defaults.max_attempts', 3);

                    if ($scheduledForFuture) {
                        $delivery->scheduled_at = $scheduledAt;
                    } else {
                        $delivery->queued_at = CarbonImmutable::now();
                    }

                    if (! $delivery->save()) {
                        throw new RuntimeException('Managed notification delivery persistence was cancelled.');
                    }

                    $deliveryIdsByChannel[$channel] = $delivery->id;
                }
            }

            if ($notification instanceof CommunicationContextAware) {
                $notification->withCommunicationContext(
                    communicationId: $communication->id,
                    deliveryIdsByChannel: $deliveryIdsByChannel,
                    ownerType: $communication->owner_type,
                    ownerId: $communication->owner_id,
                );
            }

            return [$communication, $deliveryIdsByChannel, true];
        });

        if ($created && $deliveryIdsByChannel !== []) {
            $pendingDispatch = DispatchManagedNotificationJob::dispatch(
                notifiable: $notifiable,
                notification: $notification,
                channels: array_keys($deliveryIdsByChannel),
                ownerType: $communication->owner_type,
                ownerId: $communication->owner_id,
                ownerIsGlobal: $communication->owner_type === null && $communication->owner_id === null,
                scheduledAt: $scheduledForFuture ? $scheduledAt->toIso8601String() : null,
            )->afterCommit();

            if ($scheduledForFuture) {
                $pendingDispatch->delay($scheduledAt);
            }
        }

        return ['communication' => $communication, 'created' => $created];
    }
}
