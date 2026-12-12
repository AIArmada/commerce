<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Actions;

use AIArmada\Signals\Features\Ingestion\Models\SignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\SignalOwnershipGuard;
use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use AIArmada\Signals\Features\Reporting\Api\RecordProjectionWork;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ManageSignalSubject
{
    public function __construct(private ManageSignalConsent $consents) {}

    /** @return array{records: list<array<string, mixed>>, next: string|null} */
    public function export(string $propertyId, string $subject, string $kind, ?string $after = null, int $limit = 100): array
    {
        $owner = SignalOwnershipGuard::resolveOwnerOrFail('export signal subject');
        $property = SignalOwnershipGuard::findPropertyOrFail($propertyId, $owner);
        $model = match ($kind) {
            'events' => SignalEvent::class,
            'inbox' => SignalInbox::class,
            'identities' => SignalIdentity::class,
            'sessions' => SignalSession::class,
            default => throw new InvalidArgumentException('Unknown subject record type.'),
        };
        $limit = max(1, min(1000, $limit));

        return $property->getConnection()->transaction(function () use ($property, $subject, $model, $after, $limit): array {
            $consent = SignalConsent::query()->forOwner()->where('tracked_property_id', $property->id)
                ->where('subject_hash', $this->consents->subjectHash($property->id, $subject))->sharedLock()->firstOrFail();
            $query = $model::query()->forOwner()->where('tracked_property_id', $property->id)
                ->where('consent_id', $consent->id)->orderBy('id');
            if ($after !== null) {
                $query->where('id', '>', $after);
            }

            $rows = $query->limit($limit + 1)->get();
            $page = $rows->take($limit);

            return [
                'records' => array_values($page->map(fn ($row): array => $row->toArray())->all()),
                'next' => $rows->count() > $limit ? (string) $page->last()?->getKey() : null,
            ];
        });
    }

    public function anonymize(string $propertyId, string $subject): void
    {
        $this->erase($propertyId, $subject, 'anonymized');
    }

    public function delete(string $propertyId, string $subject): void
    {
        $this->erase($propertyId, $subject, 'deleted');
    }

    private function erase(string $propertyId, string $subject, string $status): void
    {
        $owner = SignalOwnershipGuard::resolveOwnerOrFail('erase signal subject');
        $property = SignalOwnershipGuard::findPropertyOrFail($propertyId, $owner);

        $property->getConnection()->transaction(function () use ($property, $subject, $status): void {
            $property->newQuery()->forOwner()->whereKey($property->id)->lockForUpdate()->firstOrFail();
            $consent = SignalConsent::query()->forOwner()->where('tracked_property_id', $property->id)
                ->where('subject_hash', $this->consents->subjectHash($property->id, $subject))->lockForUpdate()->firstOrFail();

            $consent->update([
                'status' => $status, 'token_hash' => null, 'purposes' => [],
                'decided_at' => CarbonImmutable::now(), 'expires_at' => null,
            ]);

            $this->markAffectedBuckets($property, $consent->id);

            SignalInbox::query()->forOwner()->where('tracked_property_id', $property->id)->where('consent_id', $consent->id)->delete();
            SignalEvent::query()->forOwner()->where('tracked_property_id', $property->id)->where('consent_id', $consent->id)->delete();
            SignalSession::query()->forOwner()->where('tracked_property_id', $property->id)->where('consent_id', $consent->id)->delete();
            SignalIdentity::query()->forOwner()->where('tracked_property_id', $property->id)->where('consent_id', $consent->id)->delete();
            app(InvalidatePropertyExports::class)->invalidate($property->id);
        });
    }

    private function markAffectedBuckets(TrackedProperty $property, string $consentId): void
    {
        $work = app(RecordProjectionWork::class);
        $events = SignalEvent::query()->forOwner()->where('tracked_property_id', $property->id)->where('consent_id', $consentId)
            ->selectRaw('MIN(occurred_at) AS representative_at')
            ->groupByRaw("date_trunc('hour', occurred_at AT TIME ZONE 'UTC'), (occurred_at AT TIME ZONE ?)::date", [$property->timezone])
            ->toBase();
        $sessions = SignalSession::query()->forOwner()->where('tracked_property_id', $property->id)->where('consent_id', $consentId)
            ->selectRaw('MIN(started_at) AS representative_at')
            ->groupByRaw("date_trunc('hour', started_at AT TIME ZONE 'UTC'), (started_at AT TIME ZONE ?)::date", [$property->timezone])
            ->toBase();

        $items = [];

        foreach ($events->union($sessions)->cursor() as $bucket) {
            $items[] = [
                'eventId' => (string) Str::uuid7(),
                'propertyId' => $property->id,
                'ownerType' => $property->owner_type,
                'ownerId' => $property->owner_id === null ? null : (string) $property->owner_id,
                'occurredAt' => CarbonImmutable::parse((string) $bucket->representative_at),
                'sessionStartedAt' => null,
                'sessionDelta' => 0,
                'bouncedDelta' => 0,
                'workKind' => 'rebuild',
            ];
        }

        $work->appendBatch($items);
    }
}
