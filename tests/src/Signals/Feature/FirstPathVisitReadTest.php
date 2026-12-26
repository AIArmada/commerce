<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Ingestion\Api\FirstPathVisitRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

uses(SignalsTestCase::class);

it('returns the earliest exact timestamp for a path without a 366-day window limit', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Site', 'slug' => 'site', 'currency' => 'MYR']);
    $oldest = CarbonImmutable::parse('2024-03-10T08:15:30Z');
    $newer = CarbonImmutable::parse('2026-10-01T12:00:00Z');

    SignalEvent::query()->create([
        'consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'path' => '/old-slug',
        'occurred_at' => $newer,
    ]);
    SignalEvent::query()->create([
        'consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'path' => '/old-slug',
        'occurred_at' => $oldest,
    ]);
    SignalEvent::query()->create([
        'consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'event_name' => 'custom.other',
        'event_category' => 'engagement',
        'path' => '/old-slug',
        'occurred_at' => $oldest->subYear(),
    ]);

    $reader = app(FirstPathVisitRead::class);

    expect($reader->firstVisitedAt($property->id, '/old-slug')?->toIso8601String())->toBe($oldest->toIso8601String())
        ->and($reader->firstVisitedAt($property->id, '/old-slug', 'custom.other')?->toIso8601String())->toBe($oldest->subYear()->toIso8601String())
        ->and($reader->firstVisitedAt($property->id, '/unvisited'))->toBeNull()
        ->and($reader->firstVisitedAt($property->id, '   '))->toBeNull();
});

it('enforces owner context, property ownership and input validation', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Site', 'slug' => 'site', 'currency' => 'MYR']);
    SignalEvent::query()->create([
        'consent_basis' => 'anonymous',
        'tracked_property_id' => $property->id,
        'event_name' => 'page_view',
        'event_category' => 'page_view',
        'path' => '/owned',
        'occurred_at' => '2026-10-01T12:00:00Z',
    ]);

    $reader = app(FirstPathVisitRead::class);

    expect(fn () => $reader->firstVisitedAt('not-a-uuid', '/owned'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $reader->firstVisitedAt($property->id, '/owned', ''))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $reader->firstVisitedAt($property->id, '/owned', "bad\nname"))->toThrow(InvalidArgumentException::class);

    $other = User::query()->create(['name' => 'Other', 'email' => 'other-first-visit@example.test', 'password' => 'secret']);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($other));

    expect(fn () => $reader->firstVisitedAt($property->id, '/owned'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => OwnerContext::withOwner(null, fn (): ?CarbonImmutable => $reader->firstVisitedAt($property->id, '/owned')))->toThrow(ModelNotFoundException::class);

    config()->set('signals.owner.enabled', false);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));

    expect(fn () => $reader->firstVisitedAt($property->id, '/owned'))->toThrow(NoCurrentOwnerException::class)
        ->and(OwnerContext::withOwner(null, fn (): ?CarbonImmutable => $reader->firstVisitedAt($property->id, '/owned')))->toBeInstanceOf(CarbonImmutable::class);
});

it('creates the first path visit index and uses it for missing-path lookups', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Indexed', 'slug' => 'indexed', 'currency' => 'MYR']);
    $table = (new SignalEvent)->getTable();
    $indexes = collect(DB::select('SELECT indexname FROM pg_indexes WHERE tablename = ?', [$table]))
        ->pluck('indexname')
        ->all();

    expect($indexes)->toContain('signal_events_first_path_visit_idx');

    DB::statement('SET LOCAL enable_seqscan = off');
    $plan = collect(DB::select(
        "EXPLAIN SELECT occurred_at FROM {$table} WHERE tracked_property_id = ? AND event_name = ? AND path = ? ORDER BY occurred_at, id LIMIT 1",
        [$property->id, 'page_view', '/missing-slug'],
    ))->pluck('QUERY PLAN')->implode("\n");

    expect($plan)->toContain('signal_events_first_path_visit_idx');
});
