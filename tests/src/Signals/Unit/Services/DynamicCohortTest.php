<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Queries\SignalSegmentReportFilter;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
use Carbon\CarbonImmutable;

uses(SignalsTestCase::class);

it('selects complete actor observations from dynamic cohorts without mixing property membership', function (): void {
    $now = CarbonImmutable::now();
    $property = TrackedProperty::query()->create(['name' => 'Cohort', 'slug' => 'cohort']);
    $other = TrackedProperty::query()->create(['name' => 'Other cohort', 'slug' => 'other-cohort']);
    $members = [];

    foreach ([$property, $property, $other] as $index => $target) {
        $identity = SignalIdentity::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $target->id, 'external_id' => 'cohort-' . $index]);
        $session = SignalSession::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $target->id, 'signal_identity_id' => $identity->id, 'session_identifier' => 'cohort-' . $index, 'started_at' => $now->subDay()]);
        $members[] = $identity->id;

        for ($i = 0; $i < ($index === 0 ? 2 : 1); $i++) {
            SignalEvent::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $target->id, 'signal_identity_id' => $identity->id, 'signal_session_id' => $session->id, 'event_name' => 'custom.qualified', 'occurred_at' => $now->subDay()]);
        }

        SignalEvent::query()->create(['consent_basis' => 'anonymous', 'tracked_property_id' => $target->id, 'signal_identity_id' => $identity->id, 'signal_session_id' => $session->id, 'event_name' => 'custom.outcome', 'occurred_at' => $now->subDay()]);
    }

    $segment = SignalSegment::query()->create([
        'name' => 'Repeat visitors', 'slug' => 'repeat-visitors', 'membership_type' => 'cohort', 'lookback_days' => 7, 'minimum_events' => 2,
        'conditions' => [['field' => 'event_name', 'operator' => 'equals', 'value' => 'custom.qualified']],
    ]);

    $read = app(AnalyticsRead::class);
    $day = $now->subDay()->toDateString();
    $scope = new AnalyticsQuery($day, $day, propertyId: $property->id, segmentId: $segment->id, eventNames: ['custom.outcome']);
    $filter = app(SignalSegmentReportFilter::class);

    expect($read->query($scope)['rows'][0]['value'])->toBe('1')
        ->and($filter->applyToIdentityQuery(SignalIdentity::query()->forOwner(), $segment->id)->pluck('id')->all())->toBe([$members[0]])
        ->and($filter->applyToSessionQuery(SignalSession::query()->forOwner(), $segment->id)->pluck('signal_identity_id')->all())->toBe([$members[0]]);

    $segment->update(['minimum_events' => 3]);

    expect($read->query($scope)['rows'][0]['value'])->toBe('0');
});
