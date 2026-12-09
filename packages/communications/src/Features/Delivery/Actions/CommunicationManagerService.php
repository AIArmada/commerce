<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Communications\Contracts\CommunicationManager;
use AIArmada\Communications\Contracts\CommunicationReferenceWriter;
use AIArmada\Communications\Contracts\IdempotencyLock;
use AIArmada\Communications\Data\CommunicationContextData;
use AIArmada\Communications\Exceptions\DuplicateCommunicationException;
use AIArmada\Communications\Models\Communication;
use AIArmada\Communications\Support\EventReferenceNormalizer;
use Illuminate\Notifications\Notification;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Throwable;

final readonly class CommunicationManagerService implements CommunicationManager
{
    public function __construct(
        private DispatchManagedNotificationAction $dispatcher,
        private IdempotencyLock $idempotencyLock,
        private CommunicationReferenceWriter $referenceAttacher,
        private EventReferenceNormalizer $referenceNormalizer,
    ) {}

    public function notify(
        mixed $notifiable,
        object $notification,
        ?CommunicationContextData $context = null,
    ): string {
        if (! $notification instanceof Notification) {
            throw new InvalidArgumentException('Notification must be a Laravel notification object.');
        }

        $context ??= new CommunicationContextData;
        $idempotencyKey = $context->normalizedIdempotencyKey();
        $eventReference = $context->subjectType !== null || $context->subjectId !== null
            ? $this->referenceNormalizer->normalize($context)
            : null;

        $connection = (new Communication)->getConnection();

        return $connection->transaction(function () use ($connection, $notifiable, $notification, $context, $eventReference, $idempotencyKey): string {
            $lockKey = null;
            $rollbackState = new stdClass;
            $rollbackState->retainLock = false;

            if ($idempotencyKey !== null) {
                $lockKey = $this->scopedLockKey($idempotencyKey);
                $acquired = $this->idempotencyLock->acquire(
                    $lockKey,
                    max(1, (int) config('communications.cache.idempotency_ttl', 3600)),
                );

                if (! $acquired) {
                    $config = Communication::ownerScopeConfig();
                    $query = Communication::query();

                    if ($config->enabled) {
                        $query->forOwner($config->autoAssignOnCreate ? OwnerContext::resolveConfigured($config) : null);
                    }

                    if ($query->where('idempotency_key', $idempotencyKey)->exists()) {
                        throw new DuplicateCommunicationException($idempotencyKey);
                    }

                    throw new RuntimeException('Communication dispatch is in progress for idempotency key: ' . $idempotencyKey);
                }

                $connection->afterRollBack(function () use ($rollbackState, $lockKey): void {
                    if (! $rollbackState->retainLock) {
                        $this->idempotencyLock->release($lockKey);
                    }
                });
            }

            try {
                $communication = $this->dispatcher->handleUnique($notifiable, $notification, $context);
                $this->attachEventReference($communication, $eventReference);

                return (string) $communication->getKey();
            } catch (DuplicateCommunicationException $exception) {
                $rollbackState->retainLock = true;

                throw $exception;
            } catch (Throwable $exception) {
                if ($lockKey !== null) {
                    $this->idempotencyLock->release($lockKey);
                }

                throw $exception;
            }
        });
    }

    private function scopedLockKey(string $key): string
    {
        $config = Communication::ownerScopeConfig();
        $owner = $config->enabled ? OwnerContext::resolveConfigured($config) : null;

        if ($config->enabled) {
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
        }

        if (! $config->autoAssignOnCreate) {
            $owner = null;
        }

        return 'managed:' . hash('sha256', json_encode([
            $owner?->getMorphClass(),
            $owner === null ? null : (string) $owner->getKey(),
            $key,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array{type: string, id: string}|null  $eventReference
     */
    private function attachEventReference(Communication $communication, ?array $eventReference): void
    {
        if ($eventReference === null) {
            return;
        }

        $this->referenceAttacher->handle(
            communicationId: $communication->id,
            referenceType: $eventReference['type'],
            referenceId: $eventReference['id'],
            role: 'event',
        );
    }
}
