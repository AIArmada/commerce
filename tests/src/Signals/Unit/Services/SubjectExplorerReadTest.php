<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\SubjectExplorerRead;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Auth\Access\AuthorizationException;

uses(SignalsTestCase::class);

it('explores pseudonymous subjects with keyset timelines and owner isolation', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Subject explorer', 'slug' => 'subject-explorer']);
    $ingest = app(IngestSignalEvent::class);

    foreach (['custom.first', 'custom.second', 'custom.third'] as $index => $name) {
        $ingest->handle($property, [
            'event_name' => $name, 'event_category' => $index === 2 ? 'conversion' : 'engagement',
            'anonymous_id' => 'subject-anonymous', 'external_id' => 'private-account', 'email' => 'private@example.test',
            'session_identifier' => 'subject-session', 'occurred_at' => '2026-10-01T10:0' . $index . ':00Z',
            'idempotency_key' => 'subject-' . $index,
        ], true);
    }

    $read = app(SubjectExplorerRead::class);
    $scope = new AnalyticsQuery('2026-10-01', '2026-10-01', propertyId: $property->id);
    $visitor = $read->page($scope, 'visitor')['rows'][0];

    expect($visitor['event_count'])->toBe(3)
        ->and($visitor['outcome_count'])->toBe(1)
        ->and($visitor['session_count'])->toBe(1)
        ->and($visitor)->not->toHaveKey('email')
        ->and($visitor)->not->toHaveKey('external_id')
        ->and($visitor)->not->toHaveKey('anonymous_id');

    $session = $read->page($scope, 'session', $visitor['id'])['rows'][0];
    expect($session['event_count'])->toBe(3)
        ->and($session)->not->toHaveKey('ip_address')
        ->and($session)->not->toHaveKey('latitude');

    $first = $read->timeline($scope, 'visitor', $visitor['id'], limit: 2);
    $second = $read->timeline($scope, 'visitor', $visitor['id'], $first['next'], 2);
    expect(array_column($first['rows'], 'event_name'))->toBe(['custom.third', 'custom.second'])
        ->and(array_column($second['rows'], 'event_name'))->toBe(['custom.first'])
        ->and($first['rows'][0])->not->toHaveKey('properties')
        ->and($second['next'])->toBeNull();

    $other = User::query()->create(['name' => 'Other explorer owner', 'email' => 'other-explorer@example.test', 'password' => 'secret']);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($other));
    expect(fn () => $read->page($scope, 'visitor'))->toThrow(AuthorizationException::class)
        ->and(fn () => $read->timeline($scope, 'visitor', $visitor['id']))->toThrow(AuthorizationException::class);
});
