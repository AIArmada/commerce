<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Exceptions\CommerceSignalRecordingFailed;
use AIArmada\Signals\Exceptions\SignalConsentDenied;
use AIArmada\Signals\Features\Alerts\Api\AlertEventEvaluation;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\CrossTenantQuery;
use AIArmada\Signals\Features\Ingestion\Queries\ReadSignalConsent;
use AIArmada\Signals\Features\Ingestion\Support\ConsentProof;
use AIArmada\Signals\Features\Ingestion\Support\PrepareSignalEvent;
use AIArmada\Signals\Features\Ingestion\Support\SignalEventPropertyTypeInferrer;
use AIArmada\Signals\Features\Ingestion\Support\SignalPropertyFilter;
use AIArmada\Signals\Support\DuplicateKeyViolation;
use AIArmada\Signals\Support\RecordingTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class IngestSignalEvent
{
    public function __construct(
        private SignalEventPropertyTypeInferrer $propertyTypeInferrer,
        private ResolveSession $resolveSession,
        private SignalPropertyFilter $propertyFilter,
        private AlertEventEvaluation $alertEvaluation,
        private ReadSignalConsent $consent,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(TrackedProperty $trackedProperty, array $payload, bool $trusted, ?ConsentProof $proof = null): SignalEvent
    {
        [
            'payload' => $payload,
            'ingestionSource' => $ingestionSource,
            'sourceEventId' => $sourceEventId,
            'idempotencyKey' => $idempotencyKey,
            'occurredAt' => $occurredAt,
            'properties' => $properties,
            'revenueMinor' => $revenueMinor,
            'refundedMinor' => $refundedMinor,
            'activeDuration' => $activeDuration,
            'currency' => $currency,
        ] = app(PrepareSignalEvent::class)->prepare($trackedProperty, $payload, $trusted);

        $propertyTypes = $this->propertyTypeInferrer->infer($properties);

        try {
            $event = $this->withTrackedPropertyOwner($trackedProperty, fn (): SignalEvent => RecordingTransaction::run(function () use (
                $trackedProperty,
                $payload,
                $ingestionSource,
                $sourceEventId,
                $idempotencyKey,
                $occurredAt,
                $properties,
                $propertyTypes,
                $revenueMinor,
                $refundedMinor,
                $activeDuration,
                $currency,
                $proof
            ): SignalEvent {
                $grant = $this->consent->lock($trackedProperty, $payload, proof: $proof);

                if ($idempotencyKey !== null) {
                    $existing = CrossTenantQuery::findExistingEvent($trackedProperty, $ingestionSource, $idempotencyKey);

                    if ($existing instanceof SignalEvent) {
                        if ($existing->consent_id !== $grant->id) {
                            throw new SignalConsentDenied;
                        }

                        return $existing;
                    }
                }

                if (! $grant->allows('identity_linkage', CarbonImmutable::now())) {
                    unset($payload['external_id'], $payload['email'], $payload['traits']);
                }

                $marketing = $grant->allows('marketing', CarbonImmutable::now());

                if (! $marketing) {
                    foreach (['source', 'medium', 'campaign', 'content', 'term', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'referrer'] as $field) {
                        unset($payload[$field]);
                    }
                }

                $identity = $this->resolveIdentity($trackedProperty, $payload, $occurredAt, $proof);
                $session = $this->resolveSession->handle($trackedProperty, $identity, $payload, $proof);

                $event = new SignalEvent([
                    'tracked_property_id' => $trackedProperty->id,
                    'consent_id' => $grant->id,
                    'signal_session_id' => $session?->id,
                    'signal_identity_id' => $identity?->id,
                    'occurred_at' => $occurredAt,
                    'event_name' => (string) $payload['event_name'],
                    'event_category' => (string) ($payload['event_category'] ?? 'custom'),
                    'ingestion_source' => $ingestionSource,
                    'idempotency_key' => $idempotencyKey,
                    'source_event_id' => $sourceEventId,
                    'path' => $payload['path'] ?? null,
                    'url' => $payload['url'] ?? null,
                    'referrer' => $marketing ? ($payload['referrer'] ?? $session?->referrer) : null,
                    'source' => $marketing ? ($payload['source'] ?? ($payload['utm_source'] ?? $session?->utm_source)) : null,
                    'medium' => $marketing ? ($payload['medium'] ?? ($payload['utm_medium'] ?? $session?->utm_medium)) : null,
                    'campaign' => $marketing ? ($payload['campaign'] ?? ($payload['utm_campaign'] ?? $session?->utm_campaign)) : null,
                    'content' => $marketing ? ($payload['content'] ?? ($payload['utm_content'] ?? $session?->utm_content)) : null,
                    'term' => $marketing ? ($payload['term'] ?? ($payload['utm_term'] ?? $session?->utm_term)) : null,
                    'revenue_minor' => $revenueMinor,
                    'refunded_minor' => $refundedMinor,
                    'active_duration_milliseconds' => $activeDuration,
                    'currency' => $currency,
                    'properties' => $properties,
                    'property_types' => $propertyTypes,
                ]);

                $this->syncOwnerFromProperty($event, $trackedProperty);
                $event->save();

                if ($session instanceof SignalSession) {
                    $fresh = SignalSession::query()->lockForUpdate()->find($session->id);

                    if ($fresh instanceof SignalSession) {
                        if ($fresh->ended_at === null || $occurredAt->greaterThanOrEqualTo($fresh->ended_at)) {
                            $fresh->exit_path = $payload['path'] ?? $fresh->exit_path;
                            $fresh->ended_at = $occurredAt;
                            $fresh->duration_milliseconds = max(0, (int) ($fresh->started_at?->diffInMilliseconds($occurredAt) ?? 0));
                        }

                        $hasOtherEvents = $fresh->events()->whereKeyNot($event->id)->sharedLock()->value('id') !== null;
                        $fresh->active_duration_milliseconds = (int) $fresh->active_duration_milliseconds + $activeDuration;
                        $engaged = $hasOtherEvents || $fresh->active_duration_milliseconds >= 10000 || $event->event_category === 'conversion';
                        $fresh->bounced_at = $engaged ? null : $fresh->bounced_at ?? CarbonImmutable::now();
                        $fresh->save();
                    }
                }

                return $event;
            }, 5));
        } catch (QueryException $e) {
            if ($idempotencyKey === null || ! DuplicateKeyViolation::is($e)) {
                throw $e;
            }

            return $this->withTrackedPropertyOwner($trackedProperty, fn (): SignalEvent => RecordingTransaction::run(function () use ($trackedProperty, $payload, $ingestionSource, $idempotencyKey, $e, $proof): SignalEvent {
                $grant = $this->consent->lock($trackedProperty, $payload, proof: $proof);
                $existing = CrossTenantQuery::findExistingEvent($trackedProperty, $ingestionSource, $idempotencyKey);

                if (! $existing instanceof SignalEvent) {
                    throw $e;
                }

                if ($existing->consent_id !== $grant->id) {
                    throw new SignalConsentDenied;
                }

                return $existing;
            }));
        }

        if (! $event->wasRecentlyCreated) {
            return $event;
        }

        DB::afterCommit(function () use ($event, $trackedProperty): void {
            try {
                $this->evaluateAlertsAfterIngest($event);
            } catch (Throwable $e) {
                CommerceSignalRecordingFailed::reportSafely(
                    CommerceSignalRecordingFailed::forAlertEvaluation(
                        (string) $event->getKey(),
                        (string) $trackedProperty->getKey(),
                        $event->getAttributes()['owner_type'] ?? null,
                        $event->getAttributes()['owner_id'] ?? null,
                        $e,
                    )
                );
            }
        });

        return $event;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveIdentity(TrackedProperty $trackedProperty, array $payload, CarbonImmutable $observedAt, ?ConsentProof $proof): ?SignalIdentity
    {
        if (($payload['external_id'] ?? null) === null && ($payload['anonymous_id'] ?? null) === null) {
            return null;
        }

        return app(IdentifySignalIdentity::class)->handle($trackedProperty, $payload, $observedAt, $proof);
    }

    private function syncOwnerFromProperty(SignalEvent $model, TrackedProperty $trackedProperty): void
    {
        $model->owner_type = $trackedProperty->owner_type;
        $model->owner_id = $trackedProperty->owner_id;
    }

    private function withTrackedPropertyOwner(TrackedProperty $trackedProperty, callable $callback): mixed
    {
        $owner = OwnerContext::fromTypeAndId($trackedProperty->owner_type, $trackedProperty->owner_id);

        return OwnerContext::withOwner($owner, $callback);
    }

    private function evaluateAlertsAfterIngest(SignalEvent $event): void
    {
        $this->alertEvaluation->afterIngest((string) $event->getKey(), (string) $event->tracked_property_id, $event->owner_type, $event->owner_id);
    }
}
