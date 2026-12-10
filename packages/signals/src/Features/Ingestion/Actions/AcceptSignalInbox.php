<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Exceptions\SignalRetentionExpired;
use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSignalConsent;
use AIArmada\Signals\Features\Ingestion\Support\PrepareSignalEvent;
use AIArmada\Signals\Features\Ingestion\Support\SignalPropertyFilter;
use AIArmada\Signals\Support\SignalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class AcceptSignalInbox
{
    public function __construct(private PrepareSignalEvent $prepare, private ReadSignalConsent $consent, private SignalPropertyFilter $privacy) {}

    /**
     * @param  array<int, array<string, mixed>>  $payloads
     * @return array<int, array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}|array{status: 'rejected', code: string}>
     */
    public function acceptBatch(TrackedProperty $property, array $payloads, bool $trusted): array
    {
        $results = [];

        foreach ($payloads as $index => $payload) {
            $key = $payload['idempotency_key'] ?? null;

            if (! is_string($key) || SignalIdentifier::normalize($key) !== $key) {
                $results[$index] = ['status' => 'rejected', 'code' => 'invalid_event'];
                unset($payloads[$index]);
            }
        }

        if ($payloads === []) {
            return $results;
        }

        uasort($payloads, static fn (array $left, array $right): int => strcmp((string) $left['idempotency_key'], (string) $right['idempotency_key']));

        $owner = OwnerContext::fromTypeAndId($property->owner_type, $property->owner_id);

        if ($property->hasOwner() && $owner === null) {
            foreach ($payloads as $index => $payload) {
                $results[$index] = ['status' => 'rejected', 'code' => 'consent_denied'];
            }

            ksort($results);

            return $results;
        }

        return OwnerContext::withOwner($owner, fn (): array => $property->getConnection()->transaction(function () use ($property, $payloads, $trusted, $results): array {
            try {
                ['property' => $lockedProperty, 'grants' => $grants] = $this->consent->lockBatchEventContexts($property, $payloads);
            } catch (SignalConsentDenied) {
                foreach ($payloads as $index => $payload) {
                    $results[$index] = ['status' => 'rejected', 'code' => 'consent_denied'];
                }

                ksort($results);

                return $results;
            }

            foreach ($payloads as $index => $payload) {
                try {
                    $prepared = $this->prepare->prepare($property, $payload, $trusted);
                    $grant = $grants[$index] ?? null;

                    if ($grant === null || ! $grant->allows('analytics', CarbonImmutable::now())) {
                        throw new SignalConsentDenied;
                    }

                    $results[$index] = $property->getConnection()->transaction(fn (): array => $this->acceptPrepared($property, $lockedProperty, $grant, $prepared, $trusted));
                } catch (SignalConsentDenied) {
                    $results[$index] = ['status' => 'rejected', 'code' => 'consent_denied'];
                } catch (SignalRetentionExpired) {
                    $results[$index] = ['status' => 'rejected', 'code' => 'retention_expired'];
                } catch (InvalidArgumentException) {
                    $results[$index] = ['status' => 'rejected', 'code' => 'invalid_event'];
                }
            }

            ksort($results);

            return $results;
        }, 3));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}
     */
    public function accept(TrackedProperty $property, array $payload, bool $trusted): array
    {
        $prepared = $this->prepare->prepare($property, $payload, $trusted);
        $key = SignalIdentifier::normalize($prepared['idempotencyKey']);

        if ($key === null || $key !== $prepared['idempotencyKey']) {
            throw new InvalidArgumentException('Deferred ingestion requires a valid idempotency key.');
        }

        $owner = OwnerContext::fromTypeAndId($property->owner_type, $property->owner_id);

        if ($property->hasOwner() && $owner === null) {
            throw new SignalConsentDenied;
        }

        return OwnerContext::withOwner($owner, fn (): array => $property->getConnection()->transaction(function () use ($property, $prepared, $payload, $trusted): array {
            ['property' => $lockedProperty, 'grant' => $grant] = $this->consent->lockEventContext($property, $payload);

            return $this->acceptPrepared($property, $lockedProperty, $grant, $prepared, $trusted);
        }));
    }

    /**
     * @param  array{payload: array<string,mixed>, ingestionSource: string, sourceEventId: ?string, idempotencyKey: ?string, occurredAt: CarbonImmutable, properties: array<string,mixed>|null, revenueMinor: int, refundedMinor: int, activeDuration: int, currency: string}  $prepared
     * @return array{receipt_id: string|null, event_id: string|null, status: string, duplicate: bool}
     */
    private function acceptPrepared(TrackedProperty $property, TrackedProperty $lockedProperty, SignalConsent $grant, array $prepared, bool $trusted): array
    {
        $key = SignalIdentifier::normalize($prepared['idempotencyKey']);

        if ($key === null || $key !== $prepared['idempotencyKey']) {
            throw new InvalidArgumentException('Deferred ingestion requires a valid idempotency key.');
        }

        $revision = $grant->revision();

        if ($revision === null) {
            throw new SignalConsentDenied;
        }

        $source = $prepared['ingestionSource'];
        CrossTenantQuery::lockEventKey($property, $source, $key);
        $receipt = SignalInbox::query()->forOwner()->where('tracked_property_id', $property->id)
            ->where('ingestion_source', $source)->where('idempotency_key', $key)->first();

        if ($receipt !== null) {
            if ($receipt->consent_id !== $grant->id || $receipt->owner_type !== $property->owner_type || $receipt->owner_id !== $property->owner_id) {
                throw new SignalConsentDenied;
            }

            return ['receipt_id' => $receipt->id, 'event_id' => $receipt->event_id, 'status' => $receipt->status, 'duplicate' => true];
        }

        $existing = CrossTenantQuery::findExistingEvent($property, $source, $key);

        if ($existing !== null) {
            if ($existing->consent_id !== $grant->id) {
                throw new SignalConsentDenied;
            }

            return ['receipt_id' => null, 'event_id' => $existing->id, 'status' => 'processed', 'duplicate' => true];
        }

        CrossTenantQuery::assertOpenLockedEvent($lockedProperty, $prepared['occurredAt']);
        $safe = $this->prepare->restrict($prepared['payload'], $grant, $source);
        $safe = array_intersect_key($safe, array_flip([
            'event_name', 'event_category', 'external_id', 'anonymous_id', 'email', 'traits',
            'session_identifier', 'session_started_at', 'occurred_at', 'path', 'url', 'referrer',
            'country_code', 'device_type', 'device_brand', 'device_model', 'browser', 'browser_version',
            'os', 'os_version', 'is_bot', 'source', 'medium', 'campaign', 'content', 'term',
            'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'properties',
        ]));
        $safe['traits'] = $this->privacy->filter(is_array($safe['traits'] ?? null) ? $safe['traits'] : null);
        $marketingKeys = $this->prepare->marketingKeys((string) $safe['event_name'], is_array($safe['properties'] ?? null) ? $safe['properties'] : []);

        if ($marketingKeys !== []) {
            $safe['marketing_property_keys'] = $marketingKeys;
        }

        $safe['idempotency_key'] = $key;
        $safe['active_duration_milliseconds'] = $prepared['activeDuration'];

        if ($trusted) {
            $safe['source_event_id'] = $prepared['sourceEventId'];
            $safe['revenue_minor'] = $prepared['revenueMinor'];
            $safe['refunded_minor'] = $prepared['refundedMinor'];
            $safe['currency'] = $prepared['currency'];
        }

        $now = CarbonImmutable::now();
        $id = (string) Str::uuid7();
        $inserted = SignalInbox::query()->insertOrIgnore([
            'id' => $id, 'tracked_property_id' => $property->id,
            'owner_type' => $property->owner_type, 'owner_id' => $property->owner_id,
            'consent_id' => $grant->id, 'consent_revision' => $revision,
            'ingestion_source' => $source, 'idempotency_key' => $key,
            'payload' => json_encode($safe, JSON_THROW_ON_ERROR),
            'status' => 'pending', 'attempts' => 0, 'available_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        if ($inserted === 1) {
            return ['receipt_id' => $id, 'event_id' => null, 'status' => 'pending', 'duplicate' => false];
        }

        $row = SignalInbox::query()->forOwner()->where('tracked_property_id', $property->id)
            ->where('ingestion_source', $source)->where('idempotency_key', $key)->firstOrFail();

        if ($row->consent_id !== $grant->id || $row->owner_type !== $property->owner_type || $row->owner_id !== $property->owner_id) {
            throw new SignalConsentDenied;
        }

        return ['receipt_id' => $row->id, 'event_id' => $row->event_id, 'status' => $row->status, 'duplicate' => true];
    }
}
