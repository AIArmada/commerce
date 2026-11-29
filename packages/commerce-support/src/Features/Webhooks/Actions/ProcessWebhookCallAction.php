<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Actions;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;
use Spatie\WebhookClient\Models\WebhookCall;
use Throwable;

final class ProcessWebhookCallAction
{
    use AsAction;

    /**
     * Minutes after which a `processing` claim is considered stale (the worker
     * died without recording an outcome) and may be reclaimed.
     */
    private const STALE_PROCESSING_MINUTES = 30;

    private const MAX_COLLISION_RETRIES = 3;

    /**
     * Canonical owner key for the dedup unique.
     *
     * Ownerless deliveries hash to a fixed sentinel instead of null: null
     * never collides in a unique index, so concurrent ownerless duplicates
     * would both claim and both process. The sentinel input is
     * domain-separated from 'owner:{type}|{id}' and cannot overlap a real
     * owner hash.
     *
     * @param  array{0: string|null, 1: string|null}  $owner
     */
    public static function ownerHashFor(array $owner): string
    {
        [$type, $id] = $owner;

        if ($type === null || $id === null) {
            return hash('sha256', 'commerce-support:ownerless-webhook-delivery');
        }

        return hash('sha256', 'owner:' . $type . '|' . $id);
    }

    /**
     * Stable identity for deliveries without a provider event id.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function payloadHash(array $payload): string
    {
        $encoded = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);

        return hash('sha256', $encoded === false ? serialize($payload) : $encoded);
    }

    /**
     * @param  callable(array<string, mixed>): string  $extractEventType
     * @param  callable(array<string, mixed>): (string|null)  $extractEventId
     * @param  callable(string, array<string, mixed>): void  $processEvent
     * @param  (callable(array<string, mixed>): array{0: string|null, 1: string|null})|null  $extractOwner
     * @param  (callable(WebhookCall, string, array<string, mixed>): array<string, mixed>)|null  $claimAttributes
     * @param  (callable(?Throwable, float): array<string, mixed>)|null  $outcomeAttributes
     */
    public function handle(
        WebhookCall $webhookCall,
        callable $extractEventType,
        callable $extractEventId,
        callable $processEvent,
        ?callable $extractOwner = null,
        ?callable $claimAttributes = null,
        ?callable $outcomeAttributes = null,
    ): void {
        $claim = $this->claim($webhookCall, $extractEventType, $extractEventId, $extractOwner, $claimAttributes);

        if ($claim === null) {
            return;
        }

        [$fresh, $eventType, $payload] = $claim;
        $startedAt = hrtime(true);

        try {
            $processEvent($eventType, $payload);
        } catch (Throwable $e) {
            report($e);

            $fresh->forceFill(array_merge(
                $outcomeAttributes !== null ? $outcomeAttributes($e, (hrtime(true) - $startedAt) / 1_000_000) : [],
                [
                    'status' => 'failed',
                    'failed_at' => CarbonImmutable::now(),
                    'exception' => [
                        'class' => $e::class,
                        'message' => Str::limit($e->getMessage(), 2000),
                    ],
                ],
            ))->save();

            throw $e;
        }

        $fresh->forceFill(array_merge(
            $outcomeAttributes !== null ? $outcomeAttributes(null, (hrtime(true) - $startedAt) / 1_000_000) : [],
            [
                'status' => 'processed',
                'processed_at' => CarbonImmutable::now(),
                'failed_at' => null,
                'exception' => null,
            ],
        ))->save();
    }

    /**
     * Claim the row for processing in a short row-locked transaction.
     *
     * Cross-delivery deduplication is enforced by the
     * UNIQUE(name, event_id, event_type, owner_hash) constraint: the loser
     * of a concurrent claim marks itself processed as a duplicate without
     * running side effects. Every stamped member is non-null — deliveries
     * without a provider event id fall back to a payload hash, and
     * deliveries without an owner identity hash to the ownerless sentinel
     * — because null never collides in a unique index. The same index
     * also arbitrates sequential redeliveries.
     *
     * @param  callable(array<string, mixed>): string  $extractEventType
     * @param  callable(array<string, mixed>): (string|null)  $extractEventId
     * @param  (callable(array<string, mixed>): array{0: string|null, 1: string|null})|null  $extractOwner
     * @param  (callable(WebhookCall, string, array<string, mixed>): array<string, mixed>)|null  $claimAttributes
     * @param  array{event_type: string, event_id: string, owner_type: string|null, owner_id: string|null, owner_hash: string}|null  $identity
     * @return array{WebhookCall, string, array<string, mixed>}|null
     */
    private function claim(
        WebhookCall $webhookCall,
        callable $extractEventType,
        callable $extractEventId,
        ?callable $extractOwner,
        ?callable $claimAttributes,
        ?array $identity = null,
        int $collisionRetries = 0,
    ): ?array {
        try {
            return DB::transaction(function () use ($webhookCall, $extractEventType, $extractEventId, $extractOwner, $claimAttributes, &$identity, $collisionRetries): ?array {
                /** @var WebhookCall|null $locked */
                $locked = WebhookCall::query()
                    ->whereKey($webhookCall->getKey())
                    ->lockForUpdate()
                    ->first();

                if (! $locked instanceof WebhookCall) {
                    return null;
                }

                if ($locked->getAttribute('processed_at') !== null || $locked->getAttribute('status') === 'superseded') {
                    return null;
                }

                if ($locked->getAttribute('status') === 'processing' && ! $this->isStaleClaim($locked)) {
                    return null;
                }

                /** @var array<string, mixed> $payload */
                $payload = $locked->payload ?? [];

                if ($identity === null) {
                    [$ownerType, $ownerId] = $extractOwner !== null
                        ? $extractOwner($payload)
                        : [null, null];

                    $identity = [
                        'event_type' => $extractEventType($payload),
                        'event_id' => $extractEventId($payload) ?? self::payloadHash($payload),
                        'owner_type' => $ownerType,
                        'owner_id' => $ownerId,
                        'owner_hash' => self::ownerHashFor([$ownerType, $ownerId]),
                    ];
                }

                if ($collisionRetries > 0 && ! $this->releaseFailedHolder($locked, $identity)) {
                    $this->markProcessedAsDuplicate($locked);

                    return null;
                }

                $eventType = $identity['event_type'];
                $locked->forceFill(array_merge(
                    $claimAttributes !== null ? $claimAttributes($locked, $eventType, $payload) : [],
                    $identity,
                    ['status' => 'processing'],
                ))->save();

                return [$locked, $eventType, $payload];
            });
        } catch (QueryException $e) {
            if ($identity === null || ! $this->isUniqueViolation($e)) {
                throw $e;
            }

            if ($collisionRetries >= self::MAX_COLLISION_RETRIES) {
                throw $e;
            }

            return $this->claim($webhookCall, $extractEventType, $extractEventId, $extractOwner, $claimAttributes, $identity, $collisionRetries + 1);
        }
    }

    /**
     * Resolve a unique-key collision inside the claimant's transaction.
     *
     * Superseding the failed holder and claiming its key commit together.
     * If another transaction has already moved the key, try the write again.
     *
     * @param  array{event_type: string, event_id: string, owner_type: string|null, owner_id: string|null, owner_hash: string}  $identity
     */
    private function releaseFailedHolder(WebhookCall $webhookCall, array $identity): bool
    {
        $holder = WebhookCall::query()
            ->where('name', $webhookCall->name)
            ->whereKeyNot($webhookCall->getKey())
            ->where('event_id', $identity['event_id'])
            ->where('event_type', $identity['event_type'])
            ->where('owner_hash', $identity['owner_hash'])
            ->lockForUpdate()
            ->first();

        if (! $holder instanceof WebhookCall) {
            return true;
        }

        if ($holder->getAttribute('processed_at') !== null
            || $holder->getAttribute('status') !== 'failed') {
            return false;
        }

        $holder->forceFill([
            'status' => 'superseded',
            'event_id' => 'superseded:' . hash('sha256', (string) $holder->getKey() . ':' . microtime(true)),
        ])->save();

        return true;
    }

    private function isStaleClaim(WebhookCall $locked): bool
    {
        $updatedAt = $locked->getAttribute('updated_at');

        if (! $updatedAt instanceof CarbonImmutable && ! $updatedAt instanceof DateTimeInterface) {
            return true;
        }

        return CarbonImmutable::parse($updatedAt)->lessThan(
            CarbonImmutable::now()->subMinutes(self::STALE_PROCESSING_MINUTES)
        );
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());

        return $state === '23505' || ($state === '23000'
            && preg_match('/unique|duplicate/i', (string) ($e->errorInfo[2] ?? '')) === 1);
    }

    /**
     * Mark a duplicate delivery processed without keeping the claim stamps.
     *
     * The claim stamps the dedup identity (event_id/event_type/owner_*)
     * before dispatch. A duplicate carries no independent
     * delivery, so the stamps are cleared: consumers sharing this table key
     * their scopes off these columns (chip's Webhook model counts name +
     * non-null event_type rows), and a stamped duplicate would masquerade
     * as a real delivery.
     */
    private function markProcessedAsDuplicate(WebhookCall $call): void
    {
        $call->forceFill([
            'status' => 'processed',
            'processed_at' => CarbonImmutable::now(),
            'event_id' => null,
            'event_type' => null,
            'owner_type' => null,
            'owner_id' => null,
            'owner_hash' => null,
        ])->save();
    }
}
