<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\Signals\Exceptions\SignalRetentionExpired;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Support\ProjectionWindow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Helper for cross-tenant queries that intentionally bypass owner scoping.
 *
 * These queries stay safe by scoping to a resolved tracked property and
 * reapplying that property's owner tuple as defense in depth, so a forged
 * or reassigned property id can never leak rows across tenants.
 */
final class CrossTenantQuery
{
    public static function assertOpenLockedEvent(TrackedProperty $lockedProperty, CarbonImmutable $occurredAt): void
    {
        if (! ProjectionWindow::eventIsOpen($occurredAt, $lockedProperty->timezone, $lockedProperty->raw_pruned_before)) {
            throw new SignalRetentionExpired;
        }
    }

    public static function lockEventKey(TrackedProperty $property, string $source, string $key, bool $wait = true): bool
    {
        $identity = self::eventLockIdentity($property, $source, $key);
        $connection = $property->getConnection();

        if ($wait) {
            $connection->selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$identity]);

            return true;
        }

        return (bool) $connection->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))', [$identity]);
    }

    /** @param  list<string>  $keys */
    public static function lockEventKeys(TrackedProperty $property, string $source, array $keys): void
    {
        $keys = array_values(array_unique($keys));
        sort($keys, SORT_STRING);
        $identities = array_map(static fn (string $key): string => self::eventLockIdentity($property, $source, $key), $keys);

        if ($identities !== []) {
            $property->getConnection()->select(
                'SELECT pg_advisory_xact_lock(hashtextextended(identity, 0)) FROM jsonb_array_elements_text(CAST(? AS jsonb)) WITH ORDINALITY AS keys(identity, ordinal) ORDER BY ordinal',
                [json_encode($identities, JSON_THROW_ON_ERROR)],
            );
        }
    }

    public static function lockAnonymousIdentity(TrackedProperty $property, string $consentId, string $anonymousId, bool $wait = true): bool
    {
        $key = json_encode(['signals:anonymous', $property->id, $consentId, $anonymousId], JSON_THROW_ON_ERROR);

        if ($wait) {
            $property->getConnection()->selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);

            return true;
        }

        return (bool) $property->getConnection()->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
    }

    private static function eventLockIdentity(TrackedProperty $property, string $source, string $key): string
    {
        return json_encode(['signals:event', $property->id, $source, $key], JSON_THROW_ON_ERROR);
    }

    /** @return Builder<SignalEvent> */
    private static function eventQuery(TrackedProperty $property, string $source): Builder
    {
        return SignalEvent::query()->withoutOwnerScope()
            ->where('tracked_property_id', $property->id)
            ->where('ingestion_source', $source)
            ->where(function (Builder $query) use ($property): void {
                self::applyPropertyOwnerTuple($query, $property);
            });
    }

    public static function findExistingEvent(TrackedProperty $trackedProperty, string $ingestionSource, string $idempotencyKey): ?SignalEvent
    {
        return self::eventQuery($trackedProperty, $ingestionSource)->where('idempotency_key', $idempotencyKey)->first();
    }

    /**
     * @param  list<string>  $keys
     * @return Collection<int, SignalEvent>
     */
    public static function findExistingEvents(TrackedProperty $property, string $source, array $keys): Collection
    {
        return self::eventQuery($property, $source)->whereIn('idempotency_key', $keys)->get(['id', 'idempotency_key', 'consent_id']);
    }

    public static function findSession(TrackedProperty $trackedProperty, string $sessionIdentifier): ?SignalSession
    {
        /** @var SignalSession|null */
        return self::sessionQuery($trackedProperty, $sessionIdentifier)->first();
    }

    /**
     * @return Builder<SignalIdentity>
     */
    public static function identityQuery(TrackedProperty $trackedProperty, string $externalId): Builder
    {
        return self::identitiesForProperty($trackedProperty)->where('external_id', $externalId);
    }

    /**
     * @return Builder<SignalIdentity>
     */
    public static function identitiesForProperty(TrackedProperty $trackedProperty): Builder
    {
        return SignalIdentity::query()
            ->withoutOwnerScope()
            ->where('tracked_property_id', $trackedProperty->id)
            ->where(function (Builder $query) use ($trackedProperty): void {
                self::applyPropertyOwnerTuple($query, $trackedProperty);
            });
    }

    /**
     * @return Builder<SignalSession>
     */
    public static function sessionQuery(TrackedProperty $trackedProperty, string $sessionIdentifier): Builder
    {
        return SignalSession::query()
            ->withoutOwnerScope()
            ->where('tracked_property_id', $trackedProperty->id)
            ->where('session_identifier', $sessionIdentifier)
            ->where(function (Builder $query) use ($trackedProperty): void {
                self::applyPropertyOwnerTuple($query, $trackedProperty);
            });
    }

    /**
     * @param  Builder<covariant SignalEvent|SignalSession|SignalIdentity>  $query
     */
    private static function applyPropertyOwnerTuple(Builder $query, TrackedProperty $trackedProperty): void
    {
        if ($trackedProperty->owner_type === null || $trackedProperty->owner_id === null) {
            $query->whereNull('owner_type')->whereNull('owner_id');

            return;
        }

        $query->where('owner_type', $trackedProperty->owner_type)
            ->where('owner_id', $trackedProperty->owner_id);
    }
}
